<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Modules\Catalog\Exceptions\MalformedCatalogResponseException;
use App\Modules\Catalog\Models\Card;
use App\Modules\Catalog\Models\CardPriceSnapshot;
use App\Modules\Catalog\Models\CardTcgplayerLink;
use App\Modules\Catalog\Services\CardPriceResolver;
use App\Modules\Catalog\Services\WeekBaselines;
use App\Modules\Catalog\Tcgcsv\IdentityOutcome;
use App\Modules\Catalog\Tcgcsv\TcgcsvClient;
use App\Modules\Catalog\Tcgcsv\TcgcsvExtraGroups;
use App\Modules\Catalog\Tcgcsv\TcgcsvFallbackPrices;
use App\Modules\Catalog\Tcgcsv\TcgcsvGroupLookup;
use App\Modules\Catalog\Tcgcsv\TcgcsvPriceRow;
use App\Modules\Catalog\Tcgcsv\TcgplayerIdentityMatcher;
use App\Modules\Catalog\Tcgcsv\TcgplayerLinkDiscovery;
use App\Support\Cast;
use App\Support\DiscordAlerter;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/**
 * Pulls each linked set's TCGplayer prices from tcgcsv once per tcgcsv
 * build (about one request per group) and links prints to products.
 *
 * Every run compares tcgcsv's price with the tcgdex-synced TCGplayer
 * price for each linked print and logs the result. In fill mode (the
 * default, config tcgcsv.mode) it also writes tcgcsv's price for the
 * linked prints tcgdex sent no current TCGplayer price for today — the
 * gaps — and never touches a price tcgdex has or one entered by hand. It
 * also keeps each price that passes its checks (TcgcsvFallbackPrices) so the
 * next tcgdex sync leaves that print's row to this run when tcgdex's price is
 * missing or stale. Only a build from today's UTC day is worked in fill
 * mode. Shadow mode writes and keeps nothing; it is the rollback.
 *
 * Retries are deliberately slow: tcgcsv throttles or bans clients that
 * hammer it, so a failure or an unpublished build waits an hour, and a
 * build already pulled is never pulled again.
 */
final class SyncTcgcsvPricesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** A minutes-long pull; its connection's retry_after (900) must stay above this. */
    public int $timeout = 600;

    public bool $failOnTimeout = true;

    /** Unexpected errors (not the ones handled below) give up after this many. */
    public int $maxExceptions = 3;

    /** tcgcsv asks for a gap between requests; 150 ms keeps well inside it. */
    private const PAUSE_MICROSECONDS = 150_000;

    private const RETRY_SECONDS = 3600;

    public const BUILD_CACHE_KEY = 'tcgcsv:last_build';

    /** When the last run that fetched every group finished; CheckPricingFreshness watches it. */
    public const LAST_RUN_CACHE_KEY = 'tcgcsv:last_run';

    /**
     * A gap price this many times above or below the print's recent tcgcsv
     * price, or tcgdex's last TCGplayer price for it (see
     * TCGDEX_REFERENCE_DAYS), is held back as a likely wrong link or upstream
     * glitch — unless the move is under PLAUSIBLE_MOVE_MINOR, which a cheap
     * print can make without either. Only prices within the resolver's
     * staleness window count, so a real jump is held back for days at
     * most, never pinned to a price that is no longer shown. Older tcgcsv
     * prices are bounded by MAX_RATIO_TO_OLD_TCGCSV instead.
     */
    private const MAX_RATIO_TO_LAST = 3.0;

    /**
     * How long tcgdex's last TCGplayer price, dated by TCGplayer's own
     * update, still serves as a reference for a gap price. A frozen price
     * tcgdex keeps re-sending is judged by when TCGplayer last updated it,
     * not when we stored it, so it stops holding back real moves after
     * this many days.
     */
    private const TCGDEX_REFERENCE_DAYS = 14;

    /**
     * The bound against the print's last tcgcsv price once it is older than
     * the resolver's staleness window: a real jump is accepted after a few
     * days, an upstream glitch of an order of magnitude or more is not.
     */
    private const MAX_RATIO_TO_OLD_TCGCSV = 15.0;

    /** How far back the print's last tcgcsv price still serves as a reference. */
    private const OLD_TCGCSV_REFERENCE_DAYS = 90;

    private const PLAUSIBLE_MOVE_MINOR = 200;

    /**
     * Link methods whose first price is taken with nothing to check it
     * against. Named one by one, so a method not listed here is held.
     */
    private const TRUSTED_ON_FIRST_PRICE = ['tcgdex-price', CardTcgplayerLink::IDENTITY, 'admin'];

    /** Marks a print whose gap price was held back, keyed by "card_id|variant". */
    private const HELD_CACHE_PREFIX = 'tcgcsv:held:';

    public function __construct()
    {
        $this->onConnection('redis-long');
        $this->onQueue('tcgcsv');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [600, 1800, 3600];
    }

    /**
     * An unpublished build (or one from an earlier day, in fill mode) is
     * retried until late evening; after that the day gets no tcgcsv row and
     * the print keeps its previous one. A run started later still gets one
     * hour.
     */
    public function retryUntil(): DateTimeInterface
    {
        $cutoff = now()->setTime(23, 30);

        return now()->lt($cutoff) ? $cutoff : now()->addHour();
    }

    public function handle(TcgcsvClient $client, TcgplayerLinkDiscovery $discovery, TcgplayerIdentityMatcher $matcher): void
    {
        // So the peak logged in the summary is this run's, not an earlier job's
        // in the same worker.
        memory_reset_peak_usage();
        $identityMode = $this->identityMode();
        try {
            $build = $client->lastUpdated()->toIso8601String();
        } catch (ConnectionException|RequestException|UnexpectedValueException $e) {
            Log::channel('tcgcsv')->warning('tcgcsv build check failed; retrying later', ['error' => class_basename($e)]);
            $this->retryLaterOrStop();

            return;
        }

        if (Cache::get(self::BUILD_CACHE_KEY) === $build) {
            // Never re-pull a build already fetched (tcgcsv's guidance).
            $this->retryLaterOrStop();

            return;
        }

        // A row is dated with the UTC day it was read, so a build from an
        // earlier day (published after the last retry, or a retry that crosses
        // midnight) would show that day's prices as today's. It is left
        // unrecorded, so today's build is still pulled when it appears.
        // Shadow mode writes nothing, so an old build is compared as usual.
        if ($this->mode() === 'fill' && CarbonImmutable::parse($build)->utc()->lt(CarbonImmutable::today('UTC'))) {
            Log::channel('tcgcsv')->warning('tcgcsv build is from an earlier day; waiting for today\'s', ['build' => $build]);
            $this->retryLaterOrStop();

            return;
        }

        [$prices, $fetched, $failedGroups, $partialRetry, $identities] = $this->fetchPrices($client, $build, $identityMode !== 'off');
        // Writing waits for fill mode: shadow mode writes nothing.
        $writesIdentity = $identityMode === 'on' && $this->mode() === 'fill';

        if ($failedGroups === []) {
            // Every group has this build; recorded before linking, so a
            // later failure never re-pulls it.
            Cache::forever(self::BUILD_CACHE_KEY, $build);
        } else {
            // One report per run, not one per group.
            report(new RuntimeException('tcgcsv price groups failed: '.implode(', ', $failedGroups)));
        }

        $skipped = 0;
        $identityOutcomes = [];
        $linked = [];
        $lost = [];
        $judged = [];
        $unreadable = [];
        $identityCards = CardTcgplayerLink::where('method', CardTcgplayerLink::IDENTITY)->distinct()->pluck('card_id')->flip();
        $setIds = DB::table('set_tcgplayer_groups')->distinct()->pluck('set_id');
        Card::whereIn('set_id', $setIds)->chunkById(200, function ($cards) use ($discovery, $matcher, $identityMode, $writesIdentity, $prices, $identities, $partialRetry, $identityCards, &$skipped, &$identityOutcomes, &$linked, &$lost, &$judged, &$unreadable) {
            foreach ($cards as $card) {
                $skipped += $discovery->discover($card, $prices, $identities);

                // After discovery, so a print's existing link is the one just
                // confirmed.
                if ($identityMode !== 'off') {
                    try {
                        foreach ($matcher->evaluate($card, $prices, $identities) as $outcome) {
                            $outcome = $this->applyIdentity($discovery, $card, $outcome, $writesIdentity);
                            $identityOutcomes[] = $outcome;
                            $judged["{$card->id}|{$outcome->variant}"] = true;
                            if ($writesIdentity && $outcome->status === IdentityOutcome::NEW) {
                                $linked[] = $outcome;
                            }
                            if (! $partialRetry && isset($identityCards[$card->id]) && $this->losesIdentityLink($card, $outcome)) {
                                $lost[] = $outcome;
                            }
                        }
                    } catch (Throwable $e) {
                        // A matcher that fails must not cost the day's price fill.
                        Log::channel('tcgcsv')->warning('identity matcher failed', ['card' => $card->tcgdex_id, 'error' => class_basename($e)]);
                        $identityOutcomes[] = new IdentityOutcome($card->tcgdex_id, '*', IdentityOutcome::REFUSED, 'matcher-error');
                        $unreadable[$card->id] = true;
                    }
                }
            }
        });
        // Sent before the price work, so a later failure can't swallow it.
        $this->alertLinked($linked, $prices);
        if ($identityMode !== 'off' && ! $partialRetry) {
            try {
                array_push($lost, ...$this->unjudgedIdentityLinks($judged, $unreadable));
            } catch (QueryException $e) {
                // Only a report: it must not cost the price fill.
                report($e);
            }
        }

        $mode = $this->mode();
        [$comparison, $gaps, $priced] = $this->compare($prices);
        [$filled, $implausible, $implausibleCount, $unverified, $acceptedAfterHold, $kept, $rejected] = $mode === 'fill'
            ? $this->fillGaps($gaps, $priced, $build)
            : [0, [], 0, [], [], 0, []];

        $summary = [
            'mode' => $mode,
            'build' => $build,
            // A retry after a partial failure compares only the groups it
            // re-fetched, not the whole build.
            'partial_retry' => $partialRetry,
            'groups_ok' => count($fetched),
            'groups_fetched' => $fetched,
            'groups_failed' => count($failedGroups),
            'skipped_no_matching_subtype' => $skipped,
            'link_conflicts' => count($discovery->conflicts()),
            'link_conflicts_prints' => array_slice($discovery->conflicts(), 0, 10),
            'link_conflicts_cross_card' => count($discovery->crossCardConflicts()),
            'link_conflicts_cross_card_prints' => array_slice($discovery->crossCardConflicts(), 0, 10),
            'identity_disagreements' => count($discovery->disagreements()),
            'identity_disagreements_prints' => array_slice($discovery->disagreements(), 0, 10),
            ...$comparison,
            'gaps_filled' => $filled,
            'fallback_kept' => $kept,
            'fallback_rejected_count' => count($rejected),
            'fallback_rejected_prints' => $this->outlierLabels(array_slice($rejected, 0, 10)),
            'gaps_implausible_count' => $implausibleCount,
            'gaps_implausible' => $this->outlierLabels($implausible),
            'gaps_unverified' => count($unverified),
            'gaps_unverified_prints' => $this->outlierLabels(array_slice($unverified, 0, 10)),
            'gaps_accepted_after_hold' => $this->outlierLabels(array_slice($acceptedAfterHold, 0, 10)),
            ...($identityMode !== 'off' ? ['identity' => $this->identitySummary($identityOutcomes, $partialRetry, $writesIdentity, $linked, $lost)] : []),
            // memory_end_mb is what Horizon's per-worker 'memory' check reads
            // after the job (config/horizon.php). PHP's allocator keeps freed
            // memory, so it stays near the run's peak.
            'memory_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
            'memory_end_mb' => round(memory_get_usage(true) / 1048576, 1),
        ];

        Log::channel('tcgcsv')->info('tcgcsv sync', $summary);
        if ($summary['link_conflicts_cross_card'] > 0) {
            app(DiscordAlerter::class)->send('⚠️ '.config()->string('brand.name').": tcgcsv refused {$summary['link_conflicts_cross_card']} link(s) on a product another print holds — check them: ".implode(', ', $summary['link_conflicts_cross_card_prints']));
        }
        if ($summary['identity_disagreements'] > 0) {
            app(DiscordAlerter::class)->send('⚠️ '.config()->string('brand.name').": tcgdex names another product for {$summary['identity_disagreements']} identity link(s), which were kept — check them: ".implode(', ', $summary['identity_disagreements_prints']));
        }
        $this->alertIdentity($summary['identity'] ?? null);
        if ($implausibleCount > 0) {
            app(DiscordAlerter::class)->send('⚠️ '.config()->string('brand.name').": tcgcsv held back {$implausibleCount} implausible TCGplayer price(s) — check their links: ".implode(', ', $summary['gaps_implausible']));
        }
        if ($acceptedAfterHold !== []) {
            app(DiscordAlerter::class)->send('ℹ️ '.config()->string('brand.name').': tcgcsv wrote '.count($acceptedAfterHold).' TCGplayer price(s) after a hold expired — check their links if nobody did: '.implode(', ', $summary['gaps_accepted_after_hold']));
        }
        // Kept for reviewing tcgcsv against tcgdex even after logs rotate.
        $day = 'tcgcsv:shadow:'.now()->toDateString();
        $earlier = Cache::get($day);
        Cache::put($day, [...(is_array($earlier) ? $earlier : []), $summary], now()->addDays(30));

        if ($failedGroups !== []) {
            // Some groups are missing from this build; try them again later.
            $this->retryLaterOrStop();

            return;
        }

        Cache::forever(self::LAST_RUN_CACHE_KEY, now()->toIso8601String());
    }

    /**
     * 'fill' only when set to exactly that; anything else compares and
     * writes nothing, so a typo in the rollback switch fails safe.
     */
    private function mode(): string
    {
        $mode = config('tcgcsv.mode');
        // Once a day: retries would otherwise repeat it every hour.
        if ($mode !== 'fill' && $mode !== 'shadow' && Cache::add('tcgcsv:mode_warned:'.now()->toDateString(), true, now()->addDay())) {
            Log::channel('tcgcsv')->warning('unknown TCGCSV_MODE; running in shadow mode', ['mode' => is_scalar($mode) ? (string) $mode : gettype($mode)]);
        }

        return $mode === 'fill' ? 'fill' : 'shadow';
    }

    /**
     * 'log' or 'on' only when set to exactly that: the identity matcher judges
     * every base print and reports what it would link, and `on` also stores
     * those links. Anything else leaves it off, so a typo in the switch fails
     * safe.
     */
    private function identityMode(): string
    {
        $mode = config('tcgcsv.identity_links');

        return $mode === 'log' || $mode === 'on' ? $mode : 'off';
    }

    /**
     * What one match comes to. A new match that must not be stored becomes a
     * refusal whether or not links are being written, so a log run reports
     * what `on` would do.
     */
    private function applyIdentity(TcgplayerLinkDiscovery $discovery, Card $card, IdentityOutcome $outcome, bool $writes): IdentityOutcome
    {
        if ($outcome->status === IdentityOutcome::AGREE) {
            // An identity link made before the card said its print is stamped.
            if ($discovery->stampedUnconfirmed($card, $outcome) && $this->hasIdentityLink($card->id, $outcome->variant)) {
                return new IdentityOutcome($card->tcgdex_id, $outcome->variant, IdentityOutcome::REFUSED, 'stamped-unconfirmed');
            }
            if ($writes) {
                $discovery->confirmIdentity($card, $outcome);
            }
        }

        if ($outcome->status !== IdentityOutcome::NEW) {
            return $outcome;
        }

        $reason = $discovery->identityRefusal($card, $outcome);
        if ($reason === null && $writes && ! $discovery->linkByIdentity($card, $outcome)) {
            $reason = 'write-refused';
        }

        return $reason === null ? $outcome : new IdentityOutcome($card->tcgdex_id, $outcome->variant, IdentityOutcome::REFUSED, $reason);
    }

    /** Whether this outcome means an identity link of the print no longer matches. */
    private function losesIdentityLink(Card $card, IdentityOutcome $outcome): bool
    {
        $mismatch = $outcome->status === IdentityOutcome::DIFFERENT
            || ($outcome->status === IdentityOutcome::REFUSED && ! in_array($outcome->reason, ['group-without-identities', 'matcher-error'], true));

        return $mismatch && $this->hasIdentityLink($card->id, $outcome->variant);
    }

    private function hasIdentityLink(int $cardId, string $variant): bool
    {
        return CardTcgplayerLink::where('card_id', $cardId)->where('variant', $variant)
            ->where('method', CardTcgplayerLink::IDENTITY)->exists();
    }

    /**
     * Identity links the run gave no outcome at all: the card no longer lists
     * the print, or its set maps no group. They still price the card.
     *
     * @param  array<string, true>  $judged  "card_id|variant" with an outcome
     * @param  array<int, true>  $unreadable  card ids the matcher failed on
     * @return list<IdentityOutcome>
     */
    private function unjudgedIdentityLinks(array $judged, array $unreadable): array
    {
        return array_values(CardTcgplayerLink::where('method', CardTcgplayerLink::IDENTITY)->with('card')->get()
            ->reject(fn (CardTcgplayerLink $link) => isset($judged["{$link->card_id}|{$link->variant}"]) || isset($unreadable[$link->card_id]))
            ->map(fn (CardTcgplayerLink $link) => new IdentityOutcome((string) $link->card?->tcgdex_id, $link->variant, IdentityOutcome::REFUSED, 'not-judged'))
            ->all());
    }

    /**
     * Every identity link made this run, for a person to check: a first price
     * has no older one to bound it.
     *
     * @param  list<IdentityOutcome>  $linked
     * @param  array<int, array<int, array<string, TcgcsvPriceRow>>>  $prices
     */
    private function alertLinked(array $linked, array $prices): void
    {
        $lines = array_map(function (IdentityOutcome $o) use ($prices) {
            $market = $prices[$o->groupId][$o->productId][$o->subType]->marketMinor ?? null;
            $price = $market === null ? 'no market price' : '$'.number_format($market / 100, 2);

            $name = Cast::string($o->evidence['name'] ?? null);

            return "{$o->cardId} {$o->variant} → {$name} (#{$o->productId}) {$o->subType}, {$price}";
        }, $linked);

        // Ten to a message keeps each within Discord's length limit.
        foreach (array_chunk($lines, 10) as $chunk) {
            app(DiscordAlerter::class)->send('ℹ️ '.config()->string('brand.name').": tcgcsv linked by identity — check them:\n".implode("\n", $chunk));
        }
    }

    /**
     * Discord lines for a print the matcher would give another product, and for
     * links of its own it no longer finds.
     *
     * @param  array{mode: string, partial_retry: bool, linked: int, linked_prints: list<string>, lost: int, lost_prints: list<string>, agree: int, different: int, new: int, refused: int, refused_reasons: array<string, int>, new_prints: list<string>, different_prints: list<string>, refused_prints: list<string>}|null  $summary  the run summary's identity block
     */
    private function alertIdentity(?array $summary): void
    {
        if ($summary === null) {
            return;
        }

        $brand = config()->string('brand.name');
        if ($summary['different'] > 0) {
            app(DiscordAlerter::class)->send("⚠️ {$brand}: the identity matcher finds another product for {$summary['different']} linked print(s): ".implode(', ', $summary['different_prints']));
        }
        if ($summary['lost'] > 0) {
            app(DiscordAlerter::class)->send("⚠️ {$brand}: the identity matcher no longer finds {$summary['lost']} of its link(s), which were kept: ".implode(', ', $summary['lost_prints']));
        }
    }

    /**
     * What the identity matcher concluded over the run: how many prints agree
     * with their link, would get a different product, or would get a new link,
     * and every refusal by reason, with the first few of each named.
     *
     * A retry that re-fetched only some groups refuses the cards of the rest,
     * so its block is not comparable with a full run's.
     *
     * @param  list<IdentityOutcome>  $outcomes
     * @param  list<IdentityOutcome>  $linked  the new matches stored this run
     * @param  list<IdentityOutcome>  $lost  outcomes of identity links that no longer match
     * @return array{mode: string, partial_retry: bool, linked: int, linked_prints: list<string>, lost: int, lost_prints: list<string>, agree: int, different: int, new: int, refused: int, refused_reasons: array<string, int>, new_prints: list<string>, different_prints: list<string>, refused_prints: list<string>}
     */
    private function identitySummary(array $outcomes, bool $partialRetry, bool $writes, array $linked, array $lost): array
    {
        $named = fn (string $status) => array_values(array_filter($outcomes, fn (IdentityOutcome $o) => $o->status === $status));
        $labels = fn (array $list) => array_values(array_map(fn (IdentityOutcome $o) => $o->label(), array_slice($list, 0, 10)));
        $found = fn (IdentityOutcome $o) => "{$o->cardId} {$o->variant} → {$o->productId} {$o->subType}";
        $new = $named(IdentityOutcome::NEW);
        $different = $named(IdentityOutcome::DIFFERENT);
        $refused = $named(IdentityOutcome::REFUSED);

        $reasons = [];
        foreach ($refused as $o) {
            $reasons[(string) $o->reason] = ($reasons[(string) $o->reason] ?? 0) + 1;
        }
        ksort($reasons);

        return [
            'mode' => $writes ? 'on' : 'log',
            'partial_retry' => $partialRetry,
            'linked' => count($linked),
            'linked_prints' => array_map($found, array_slice($linked, 0, 10)),
            'lost' => count($lost),
            'lost_prints' => $labels($lost),
            'agree' => count($named(IdentityOutcome::AGREE)),
            'different' => count($different),
            'new' => count($new),
            'refused' => count($refused),
            'refused_reasons' => $reasons,
            'new_prints' => array_map($found, array_slice($new, 0, 10)),
            'different_prints' => array_map($found, array_slice($different, 0, 10)),
            'refused_prints' => $labels($refused),
        ];
    }

    /** Release for an hour, or end quietly when the day's window is over. */
    private function retryLaterOrStop(): void
    {
        if (now()->addSeconds(self::RETRY_SECONDS)->lt($this->retryUntil())) {
            $this->release(self::RETRY_SECONDS);
        }
    }

    /**
     * This build's prices for every configured group not already fetched
     * from it, groupId → productId → subType → row. Each group remembers
     * the build it last fetched, so a retry after a partial failure pulls
     * only the groups that failed. A group that fails for an expected
     * reason is skipped and named; a throttle (429) or a lost connection
     * stops the loop, since every later request would fail the same way,
     * and the remaining groups wait for the hourly retry. Anything else is
     * a bug and propagates.
     *
     * The extra groups (config tcgcsv.extra_groups) are fetched too, with
     * their products' names and numbers, which identify a product for a card
     * no set maps it to; a group whose products can't be read counts as
     * failed as a whole.
     *
     * Each fetched group whose products were read is also kept as a
     * TcgcsvGroupLookup.
     *
     * @return array{array<int, array<int, array<string, TcgcsvPriceRow>>>, list<int>, list<int>, bool, array<int, array<int, array{name: string, number: ?string}>>}
     */
    private function fetchPrices(TcgcsvClient $client, string $build, bool $identityLog = false): array
    {
        $extraGroups = collect(TcgcsvExtraGroups::ids());
        $all = DB::table('set_tcgplayer_groups')->distinct()->pluck('group_id')
            ->merge(CardTcgplayerLink::whereNotNull('group_id')->distinct()->pluck('group_id'))
            ->merge($extraGroups)
            ->map(fn (mixed $g): int => Cast::int($g))->unique()->sort()->values();
        $groups = $all->reject(fn (int $g) => Cache::get("tcgcsv:group:{$g}") === $build)->values();

        $prices = [];
        $identities = [];
        $fetched = [];
        $failed = [];

        foreach ($groups as $i => $groupId) {
            if ($i > 0) {
                usleep(self::PAUSE_MICROSECONDS);
            }

            try {
                foreach ($client->prices($groupId) as $row) {
                    $prices[$groupId][$row->productId][$row->subType] = $row;
                }
                if ($extraGroups->contains($groupId)) {
                    usleep(self::PAUSE_MICROSECONDS);
                    $identities[$groupId] = $client->products($groupId);
                } elseif ($identityLog) {
                    usleep(self::PAUSE_MICROSECONDS);
                    $identities = $this->setIdentities($client, $groupId, $identities);
                }
                if (! empty($identities[$groupId])) {
                    $rows = array_merge([], ...array_map(array_values(...), array_values($prices[$groupId] ?? [])));
                    try {
                        app(TcgcsvGroupLookup::class)->put($groupId, $build, $identities[$groupId], $rows);
                    } catch (Throwable $e) {
                        // Only the hand-link command reads it: it must not cost the price fill.
                        Log::channel('tcgcsv')->warning('tcgcsv link lookup not stored', ['group' => $groupId, 'error' => class_basename($e)]);
                    }
                }
                // Last, so a failure above leaves the group to be pulled again.
                Cache::put("tcgcsv:group:{$groupId}", $build, now()->addDays(2));
                $fetched[] = $groupId;
            } catch (ConnectionException|RequestException|UnexpectedValueException|MalformedCatalogResponseException $e) {
                Log::channel('tcgcsv')->warning('tcgcsv group failed', ['group' => $groupId, 'error' => class_basename($e)]);
                $failed[] = $groupId;
                // Prices read before the products failed would be linked and
                // priced without an identity check; the retry re-reads both.
                unset($prices[$groupId]);

                if ($e instanceof ConnectionException || ($e instanceof RequestException && $e->response->status() === 429)) {
                    // Stop: tcgcsv throttles a client for 10 minutes, and a
                    // dropped connection won't come back mid-loop.
                    $failed = [...$failed, ...$groups->slice($i + 1)->values()->all()];

                    break;
                }
            }
        }

        return [$prices, $fetched, $failed, $groups->count() < $all->count(), $identities];
    }

    /**
     * A mapped group's products, for the identity matcher. Unlike an extra
     * group's, a failure here costs only the matcher that group's cards (it
     * refuses them): the group's prices are used as before. A throttle or a
     * lost connection still propagates, to stop the loop as for prices.
     *
     * @param  array<int, array<int, array{name: string, number: ?string}>>  $identities
     * @return array<int, array<int, array{name: string, number: ?string}>>
     */
    private function setIdentities(TcgcsvClient $client, int $groupId, array $identities): array
    {
        try {
            $identities[$groupId] = $client->products($groupId);
        } catch (RequestException $e) {
            if ($e->response->status() === 429) {
                throw $e;
            }
            Log::channel('tcgcsv')->warning('tcgcsv products failed; identity matcher skips the group', ['group' => $groupId, 'error' => class_basename($e)]);
        } catch (UnexpectedValueException|MalformedCatalogResponseException $e) {
            Log::channel('tcgcsv')->warning('tcgcsv products failed; identity matcher skips the group', ['group' => $groupId, 'error' => class_basename($e)]);
        }

        return $identities;
    }

    /**
     * How tcgcsv's price for each linked print compares with the TCGplayer
     * price tcgdex synced for it today (last updated by TCGplayer within the
     * resolver's staleness window — a frozen price tcgdex keeps re-sending is
     * not a current one), and how many linked prints tcgdex sent no price for
     * today — the gaps tcgcsv fills, returned alongside the stats and the
     * linked prints tcgdex does price. Yesterday's tcgdex row doesn't count:
     * the midnight sync writes nothing for a print tcgdex stopped pricing, so
     * the evening run is what keeps it current. A row with no TCGplayer date
     * is judged by its capture day alone. Covers only the groups this run
     * fetched.
     *
     * @param  array<int, array<int, array<string, TcgcsvPriceRow>>>  $prices
     * @return array{array{compared: int, within_2_percent: int, median_diff_percent: float|null, over_25_percent_count: int, over_25_percent: list<string>, linked_without_tcgdex_price: int}, list<array{CardTcgplayerLink, TcgcsvPriceRow}>, list<array{CardTcgplayerLink, TcgcsvPriceRow}>}
     */
    private function compare(array $prices): array
    {
        $current = CarbonImmutable::today()->subDays(CardPriceResolver::STALE_AFTER_DAYS);
        $tcgdex = DB::table('card_price_snapshots')
            ->where('source', 'tcgplayer')->where('origin', 'tcgdex')
            ->where('captured_on', '>=', CarbonImmutable::today()->toDateString())
            ->where(fn ($q) => $q->whereNull('source_updated_at')->orWhere('source_updated_at', '>=', $current))
            ->whereNotNull('market_minor')
            ->selectRaw('DISTINCT ON (card_id, variant) card_id, variant, market_minor')
            ->orderBy('card_id')->orderBy('variant')->orderByDesc('captured_on')
            ->get()
            ->mapWithKeys(fn ($s) => ["{$s->card_id}|{$s->variant}" => (int) $s->market_minor]);

        $diffs = [];
        $outliers = [];
        $outlierCount = 0;
        $gaps = [];
        $priced = [];

        $links = CardTcgplayerLink::query()->whereNotNull('group_id')->get(['card_id', 'variant', 'product_id', 'sub_type', 'group_id', 'method', 'verified_at']);
        foreach ($links as $link) {
            $row = $prices[(int) $link->group_id][$link->product_id][$link->sub_type] ?? null;
            if ($row === null || $row->marketMinor === null || $row->marketMinor <= 0) {
                continue;
            }

            $theirs = $tcgdex["{$link->card_id}|{$link->variant}"] ?? null;
            if ($theirs === null || $theirs === 0) {
                $gaps[] = [$link, $row];

                continue;
            }

            $priced[] = [$link, $row];
            $diff = abs($row->marketMinor - $theirs) / $theirs;
            $diffs[] = $diff;
            if ($diff > 0.25) {
                $outlierCount++;
                if (count($outliers) < 10) {
                    $outliers[] = [$link->card_id, $link->variant];
                }
            }
        }

        return [[
            'compared' => count($diffs),
            'within_2_percent' => count(array_filter($diffs, fn (float $d) => $d <= 0.02)),
            'median_diff_percent' => $this->medianPercent($diffs),
            'over_25_percent_count' => $outlierCount,
            'over_25_percent' => $this->outlierLabels($outliers),
            'linked_without_tcgdex_price' => count($gaps),
        ], $gaps, $priced];
    }

    /**
     * Writes tcgcsv's price as today's TCGplayer price for each gap,
     * except an implausible one (see MAX_RATIO_TO_LAST), or one whose link
     * only tcgdex's third-party ids vouch for (TRUST 1, served
     * inconsistently) while no tcgcsv price from the last OLD_TCGCSV_REFERENCE_DAYS or tcgdex price exists to check it against —
     * those are counted as unverified. A held-back print is remembered for
     * a week (HELD_CACHE_PREFIX), so a price written once its hold has
     * expired, with no recent price left to check it against, is reported rather
     * than going live unnoticed. A row tcgdex or a
     * person wrote for today is never overwritten — tcgdex's sync may land
     * between the comparison and this write — so only a missing row or
     * tcgcsv's own earlier one for today is set.
     *
     * A gap whose row for today tcgdex or a person already wrote is left
     * alone before any check, so it is neither held back nor reported for a
     * price that would not be written anyway. Every price that passes its
     * checks, a gap's or that of a print tcgdex does price, is also kept
     * for the next tcgdex sync to fall back on (TcgcsvFallbackPrices); only
     * a gap's check is held back and reported.
     *
     * @param  list<array{CardTcgplayerLink, TcgcsvPriceRow}>  $gaps
     * @param  list<array{CardTcgplayerLink, TcgcsvPriceRow}>  $priced  linked prints tcgdex does price
     * @return array{int, list<array{int, string}>, int, list<array{int, string}>, list<array{int, string}>, int, list<array{int, string}>} filled, the first implausible [card_id, variant], how many were implausible, the unverified, the accepted after a hold, how many prices were kept, the prices rejected for a print tcgdex already wrote today
     */
    private function fillGaps(array $gaps, array $priced, string $build): array
    {
        $today = CarbonImmutable::today();
        $fallback = app(TcgcsvFallbackPrices::class);
        $cardIds = array_values(array_unique(array_map(fn (array $pair) => $pair[0]->card_id, [...$gaps, ...$priced])));
        $since = $today->subDays(CardPriceResolver::STALE_AFTER_DAYS)->toDateString();
        $lastTcgcsv = $this->latestMarket($cardIds, fn ($q) => $q->where('source', 'tcgplayer')->where('origin', 'tcgcsv')
            ->where('captured_on', '>=', $since)->where('captured_on', '<', $today->toDateString()));
        $lastTcgdex = $this->latestMarket($cardIds, fn ($q) => $q->where('source', 'tcgplayer')->where('origin', 'tcgdex')
            ->where('source_updated_at', '>=', $today->subDays(self::TCGDEX_REFERENCE_DAYS)));
        $lastTcgcsvAny = $this->latestMarket($cardIds, fn ($q) => $q->where('source', 'tcgplayer')->where('origin', 'tcgcsv')
            ->where('captured_on', '>=', $today->subDays(self::OLD_TCGCSV_REFERENCE_DAYS)->toDateString())
            ->where('captured_on', '<', $today->toDateString()));
        $writtenToday = DB::table('card_price_snapshots')
            ->whereIn('card_id', $cardIds)->where('source', 'tcgplayer')
            ->where('captured_on', $today->toDateString())->where('origin', '<>', 'tcgcsv')
            ->get(['card_id', 'variant'])
            ->mapWithKeys(fn ($s) => ["{$s->card_id}|{$s->variant}" => true]);

        $filled = 0;
        $implausible = [];
        $implausibleCount = 0;
        $unverified = [];
        $acceptedAfterHold = [];
        $keep = [];
        $rejected = [];
        $filledCards = [];

        foreach ($gaps as [$link, $row]) {
            $key = "{$link->card_id}|{$link->variant}";
            $market = (int) $row->marketMinor;
            $entry = $fallback->entryFor($row, $build);
            if ($entry === null) {
                continue;
            }
            $verdict = $this->verdict($link, $market, $lastTcgcsv[$key] ?? null, $lastTcgcsvAny[$key] ?? null, $lastTcgdex[$key] ?? null);
            if (isset($writtenToday[$key])) {
                if ($verdict === 'accept') {
                    $keep[] = [(int) $link->card_id, (string) $link->variant, $row];
                } else {
                    $rejected[] = [(int) $link->card_id, (string) $link->variant];
                }

                continue;
            }
            if ($verdict === 'unverified') {
                $unverified[] = [(int) $link->card_id, (string) $link->variant];

                continue;
            }
            if ($verdict === 'implausible') {
                $implausibleCount++;
                Cache::put(self::HELD_CACHE_PREFIX.$key, true, now()->addDays(7));
                if (count($implausible) < 10) {
                    $implausible[] = [(int) $link->card_id, (string) $link->variant];
                }

                continue;
            }
            $keep[] = [(int) $link->card_id, (string) $link->variant, $row];

            $snapshot = CardPriceSnapshot::firstOrNew([
                'card_id' => $link->card_id,
                'source' => 'tcgplayer',
                'variant' => $link->variant,
                'captured_on' => $today->toDateString(),
            ]);
            if ($snapshot->exists && $snapshot->origin !== 'tcgcsv') {
                continue;
            }

            $snapshot->fill($fallback->snapshotAttributes($entry));

            try {
                $snapshot->save();
            } catch (UniqueConstraintViolationException) {
                // tcgdex wrote this print's row for today after the lookup; it wins.
                continue;
            }
            $filled++;
            $filledCards[(int) $link->card_id] = true;
            // Reported only when nothing was left to check it against — a
            // price that came back in line passed its check.
            if (Cache::pull(self::HELD_CACHE_PREFIX.$key) !== null && ($lastTcgcsv[$key] ?? null) === null && ($lastTcgdex[$key] ?? null) === null) {
                $acceptedAfterHold[] = [(int) $link->card_id, (string) $link->variant];
            }
        }

        // The filled prints' 7-day moves are measured from today's price from here on. The prices are already
        // written (no transaction here), so a query error in the refresh is reported and left to the nightly rebuild.
        try {
            app(WeekBaselines::class)->refreshCards(array_keys($filledCards));
        } catch (QueryException $e) {
            report($e);
        }

        foreach ($priced as [$link, $row]) {
            $key = "{$link->card_id}|{$link->variant}";
            if ($this->verdict($link, (int) $row->marketMinor, $lastTcgcsv[$key] ?? null, $lastTcgcsvAny[$key] ?? null, $lastTcgdex[$key] ?? null) === 'accept') {
                $keep[] = [(int) $link->card_id, (string) $link->variant, $row];
            }
        }

        // A print tcgdex already wrote today can't be held back or written,
        // but a price rejected for it is counted, so a frozen tcgdex row
        // that keeps being written doesn't go unnoticed.
        return [$filled, $implausible, $implausibleCount, $unverified, $acceptedAfterHold, $fallback->putMany($keep, $build), $rejected];
    }

    /**
     * Whether a tcgcsv price may be used: 'unverified' when its link only
     * tcgdex's third-party ids vouch for has no price of the print to check
     * it against — a tcgcsv one from the last OLD_TCGCSV_REFERENCE_DAYS or a
     * tcgdex one (see TCGDEX_REFERENCE_DAYS) —, 'implausible' when it is far
     * from a reference, otherwise 'accept'. A vouched link (admin, or
     * identity-verified) skips the wide bound against an old tcgcsv price: a
     * confirmed link's real jump is not held. The bound against tcgcsv's last
     * price is MAX_RATIO_TO_LAST while that price is recent and
     * MAX_RATIO_TO_OLD_TCGCSV once it is not, so a held jump is accepted after
     * a few days.
     *
     * A link to an extra group's product whose identity was verified (name
     * and number match the card's) is vouched for like an admin's: it is
     * never 'unverified'.
     *
     * @return 'accept'|'implausible'|'unverified'
     */
    private function verdict(CardTcgplayerLink $link, int $market, ?int $lastTcgcsv, ?int $lastTcgcsvAny, ?int $lastTcgdex): string
    {
        $vouched = $link->method === 'admin' || $this->identityVerified($link);

        if (! $vouched && $lastTcgcsvAny === null && $lastTcgdex === null && ! in_array($link->method, self::TRUSTED_ON_FIRST_PRICE, true)) {
            return 'unverified';
        }

        if ($this->farFrom($market, $lastTcgcsv, self::MAX_RATIO_TO_LAST)
            || $this->farFrom($market, $lastTcgdex, self::MAX_RATIO_TO_LAST)
            || ($lastTcgcsv === null && ! $vouched && $this->farFrom($market, $lastTcgcsvAny, self::MAX_RATIO_TO_OLD_TCGCSV))) {
            return 'implausible';
        }

        return 'accept';
    }

    /**
     * Whether the link is to an extra group's product whose name and number
     * were checked against the card's. An admin link is vouched for by the
     * admin, whatever its group.
     */
    private function identityVerified(CardTcgplayerLink $link): bool
    {
        return $link->method !== 'admin' && $link->verified_at !== null
            && in_array((int) $link->group_id, TcgcsvExtraGroups::ids(), true);
    }

    /**
     * The newest priced market_minor per "card_id|variant" among the given
     * cards' snapshots that $scope selects.
     *
     * @param  list<int>  $cardIds
     * @param  callable(Builder): mixed  $scope
     * @return array<string, int>
     */
    private function latestMarket(array $cardIds, callable $scope): array
    {
        if ($cardIds === []) {
            return [];
        }

        $query = DB::table('card_price_snapshots')->whereIn('card_id', $cardIds)->whereNotNull('market_minor');
        $scope($query);

        return $query->selectRaw('DISTINCT ON (card_id, variant) card_id, variant, market_minor')
            ->orderBy('card_id')->orderBy('variant')->orderByDesc('captured_on')
            ->get()
            ->mapWithKeys(fn ($s) => ["{$s->card_id}|{$s->variant}" => (int) $s->market_minor])
            ->all();
    }

    /** Whether $price is more than $ratio times off $reference, by more than a cheap print's move. */
    private function farFrom(int $price, ?int $reference, float $ratio): bool
    {
        if ($reference === null || $reference <= 0 || abs($price - $reference) <= self::PLAUSIBLE_MOVE_MINOR) {
            return false;
        }

        return $price > $reference * $ratio || $price * $ratio < $reference;
    }

    /** @param  list<float>  $values */
    private function medianPercent(array $values): ?float
    {
        if ($values === []) {
            return null;
        }

        sort($values);
        $mid = intdiv(count($values), 2);
        $median = count($values) % 2 === 1 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;

        return round($median * 100, 2);
    }

    /**
     * The first outliers as "tcgdex id + variant" labels for the log.
     *
     * @param  list<array{int, string}>  $outliers  [card_id, variant]
     * @return list<string>
     */
    private function outlierLabels(array $outliers): array
    {
        /** @var array<int, string> $ids cards.tcgdex_id is a non-null string column */
        $ids = Card::whereIn('id', array_column($outliers, 0))->pluck('tcgdex_id', 'id')->all();

        return array_map(fn (array $o) => ($ids[$o[0]] ?? "card {$o[0]}")." {$o[1]}", $outliers);
    }
}
