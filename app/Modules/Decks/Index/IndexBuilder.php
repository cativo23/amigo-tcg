<?php

declare(strict_types=1);

namespace App\Modules\Decks\Index;

use App\Modules\Catalog\Tcgdex\TcgdexPayload;
use App\Modules\Decks\Rules\Fold;
use App\Modules\Decks\Rules\Legality;
use Closure;
use DomainException;
use RuntimeException;

/**
 * Builds the Standard card index from tcgdex: every printing of a card that
 * is legal by regulation mark, set rule, Basic Energy or reprint. The key
 * order, sort and JSON flags are fixed so the output is reproducible byte
 * for byte.
 *
 * @phpstan-import-type Rules from SetRules
 *
 * @phpstan-type Detail array<array-key, mixed>
 * @phpstan-type Source array{detail: Detail, setCode: string, setRelease: string|null}
 * @phpstan-type IndexCard array{n: string, f: string, s: string, c: string, i: string, k: string, m?: string, b?: int, a?: int, r?: int, x?: int, e?: int, p?: string}
 */
final class IndexBuilder
{
    private const IMAGE_HOST = 'https://assets.tcgdex.net/en/';

    /** Sets released from this date are fetched in full; older ones only for cards sharing a legal name. */
    private const FULL_FETCH_FROM = '2023-01-01';

    public function __construct(private readonly TcgdexSource $source, private readonly ?Closure $log = null) {}

    /**
     * @param  Rules  $setRules
     * @param  bool  $refreshSets  re-read the set list and every set from tcgdex instead of the disk cache
     * @return array{json: string, count: int, hash: string, sets: list<string>}
     *
     * @throws RuntimeException when a set's legality is unknown or a card has no set abbreviation
     */
    public function build(array $setRules, string $today, bool $refreshSets = false): array
    {
        $this->log('Fetching sets...');
        if ($refreshSets) {
            $this->source->forget('/sets');
        }
        $briefs = $this->source->get('/sets');
        $briefIds = array_values(array_map(fn (mixed $b): string => TcgdexPayload::required($b, 'id'), $briefs));

        if ($refreshSets) {
            foreach ($briefIds as $id) {
                $this->source->forget("/sets/{$id}");
            }
        }
        $this->source->prefetch(array_map(fn (string $id): string => "/sets/{$id}", $briefIds));
        $sets = [];
        foreach ($briefIds as $id) {
            $set = $this->source->get("/sets/{$id}");
            // tcgdex also lists Pokémon TCG Pocket (the mobile game); those are not the physical TCG.
            if (TcgdexPayload::string(TcgdexPayload::map($set, 'serie'), 'id') !== 'tcgp') {
                $sets[] = $set;
            }
        }

        $recentSets = array_values(array_filter($sets, fn (array $s): bool => $this->isRecent($s)));
        $this->log('Recent sets: '.count($recentSets).'. Fetching card details...');
        $recent = [];
        foreach ($recentSets as $set) {
            array_push($recent, ...$this->fetchSet($set, null));
        }

        $legalNames = [];
        foreach ($recent as $card) {
            $mark = TcgdexPayload::string($card['detail'], 'regulationMark');
            if ($mark !== null && $mark !== '' && strcmp($mark, 'H') >= 0) {
                $legalNames[TcgdexPayload::required($card['detail'], 'name')] = true;
            }
        }
        $olderSets = array_values(array_filter($sets, fn (array $s): bool => ! $this->isRecent($s)));
        $this->log('Older sets: '.count($olderSets).'. Fetching only cards sharing a legal name ('.count($legalNames).' names)...');
        $older = [];
        foreach ($olderSets as $set) {
            array_push($older, ...$this->fetchSet($set, $legalNames));
        }

        $index = $this->buildIndex([...$recent, ...$older], $setRules, $today);

        $missingCode = array_values(array_filter($index, fn (array $c): bool => $c['s'] === ''));
        if ($missingCode !== []) {
            $names = implode(', ', array_column(array_slice($missingCode, 0, 5), 'n'));
            throw new RuntimeException("Cards without an official set abbreviation: {$names}");
        }

        usort($index, fn (array $a, array $b): int => [strcmp($a['f'], $b['f']), strcmp($a['s'], $b['s']), strcmp($a['c'], $b['c'])] <=> [0, 0, 0]);

        $json = json_encode($index, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);

        return [
            'json' => $json,
            'count' => count($index),
            'hash' => substr(hash('sha256', $json), 0, 10),
            'sets' => $briefIds,
        ];
    }

    /**
     * Keeps every printing of a Standard-legal card; throws once, listing every set whose legality is unknown.
     *
     * @param  list<Source>  $cards
     * @param  Rules  $setRules
     * @return list<IndexCard>
     */
    public function buildIndex(array $cards, array $setRules, string $today): array
    {
        $legalByMark = array_values(array_filter(array_map(fn (array $c): array => $this->toRawCard($c), $cards), Legality::hasLegalMark(...)));
        $context = ['today' => $today, 'setRules' => $setRules, 'legalByMark' => $legalByMark];

        $unknown = [];
        $kept = [];
        foreach ($cards as $card) {
            try {
                if (Legality::isLegal($this->toRawCard($card), $context)) {
                    $kept[] = $card;
                }
            } catch (DomainException) {
                $id = TcgdexPayload::required(TcgdexPayload::map($card['detail'], 'set'), 'id');
                $unknown[$id] = ($unknown[$id] ?? 0) + 1;
            }
        }

        if ($unknown !== []) {
            $list = implode(', ', array_map(fn ($id, $n): string => "{$id} ({$n} cards)", array_keys($unknown), $unknown));
            throw new RuntimeException("Unknown legality for sets: {$list}. Add each to set-rules.json or fix its regulation marks.");
        }

        return array_map(fn (array $c): array => $this->toIndexCard($c['detail'], $c['setCode']), $kept);
    }

    /**
     * @param  Source  $card
     * @return array{id: string, name: string, setId: string, mark: string|null, text: string, basicEnergy: bool|null, setRelease: string|null}
     */
    public function toRawCard(array $card): array
    {
        $d = $card['detail'];

        return [
            'id' => TcgdexPayload::required($d, 'id'),
            'name' => TcgdexPayload::required($d, 'name'),
            'setId' => TcgdexPayload::required(TcgdexPayload::map($d, 'set'), 'id'),
            'mark' => $this->mark($d),
            'text' => $this->cardText($d),
            'basicEnergy' => $this->isBasicEnergy($d) ?: null,
            'setRelease' => $card['setRelease'],
        ];
    }

    /**
     * @param  Detail  $d
     * @return IndexCard
     */
    public function toIndexCard(array $d, string $setCode): array
    {
        $name = TcgdexPayload::required($d, 'name');
        $category = $d['category'] ?? null;
        $image = TcgdexPayload::string($d, 'image');

        $card = [
            'n' => $name,
            'f' => Fold::fold($name),
            's' => $setCode,
            'c' => TcgdexPayload::required($d, 'localId'),
            'i' => $image === null ? '' : (string) preg_replace('/^'.preg_quote(self::IMAGE_HOST, '/').'/', '', $image, 1),
            'k' => $category === 'Pokemon' ? 'P' : ($category === 'Trainer' ? 'T' : 'E'),
        ];

        $mark = $this->mark($d);
        if ($mark !== null) {
            $card['m'] = $mark;
        }
        if ($category === 'Pokemon' && ($d['stage'] ?? null) === 'Basic') {
            $card['b'] = 1;
        }
        $rarity = $d['rarity'] ?? null;
        if ($rarity === 'ACE SPEC Rare') {
            $card['a'] = 1;
        }
        if ($category === 'Pokemon' && str_starts_with($name, 'Radiant ')) {
            $card['r'] = 1;
        }
        if (is_string($rarity) && $rarity !== '' && preg_match('/prism/i', $rarity)) {
            $card['x'] = 1;
        }
        if ($this->isBasicEnergy($d)) {
            $card['e'] = 1;
        }
        $evolveFrom = $d['evolveFrom'] ?? null;
        if ($category === 'Pokemon' && is_string($evolveFrom) && $evolveFrom !== '') {
            $card['p'] = $evolveFrom;
        }

        return $card;
    }

    /** @param Detail $d */
    private function mark(array $d): ?string
    {
        $mark = TcgdexPayload::scalar($d, 'regulationMark');

        return Legality::normalizeMark($mark === null ? null : (string) $mark);
    }

    /** @param Detail $d */
    private function isBasicEnergy(array $d): bool
    {
        return ($d['category'] ?? null) === 'Energy' && ($d['energyType'] ?? null) === 'Normal';
    }

    /**
     * Normalized effect, ability and attack text, used to compare reprints. Empty for Basic Energy.
     *
     * @param  Detail  $d
     */
    private function cardText(array $d): string
    {
        if ($this->isBasicEnergy($d)) {
            return '';
        }

        $parts = [TcgdexPayload::scalar($d, 'effect')];
        foreach (TcgdexPayload::map($d, 'abilities') as $ability) {
            array_push($parts, TcgdexPayload::scalar($ability, 'name'), TcgdexPayload::scalar($ability, 'effect'));
        }
        foreach (TcgdexPayload::map($d, 'attacks') as $attack) {
            array_push($parts, TcgdexPayload::scalar($attack, 'name'), TcgdexPayload::scalar($attack, 'damage'), TcgdexPayload::scalar($attack, 'effect'));
        }

        $kept = array_filter($parts, fn (int|float|string|bool|null $p): bool => $p !== null && $p !== '');

        return Fold::fold(implode(' ', array_map(strval(...), $kept)));
    }

    /** @param array<array-key, mixed> $set */
    private function isRecent(array $set): bool
    {
        $release = TcgdexPayload::string($set, 'releaseDate');

        return $release !== null && $release !== '' && strcmp($release, self::FULL_FETCH_FROM) >= 0;
    }

    /**
     * @param  array<array-key, mixed>  $set
     * @param  array<string, true>|null  $only  card names to keep, or null for every card
     * @return list<Source>
     */
    private function fetchSet(array $set, ?array $only): array
    {
        $wanted = [];
        foreach (TcgdexPayload::map($set, 'cards') as $card) {
            if ($only === null || isset($only[TcgdexPayload::required($card, 'name')])) {
                $wanted[] = TcgdexPayload::required($card, 'id');
            }
        }

        // tcgdex lists a few malformed ids (e.g. "exu-?") that have no detail page.
        $ids = [];
        foreach ($wanted as $id) {
            if (preg_match('/^[A-Za-z0-9_.-]+$/D', $id) === 1) {
                $ids[] = $id;
            } else {
                $this->log("Skipping malformed card id: {$id}");
            }
        }

        $this->source->prefetch(array_map(fn (string $id): string => "/cards/{$id}", $ids));

        $official = TcgdexPayload::scalar(TcgdexPayload::map($set, 'abbreviation'), 'official');
        $online = TcgdexPayload::scalar($set, 'tcgOnline');
        $setCode = (string) (($official !== null && $official !== '') ? $official : ($online ?? ''));
        $release = TcgdexPayload::string($set, 'releaseDate');

        $out = [];
        foreach ($ids as $id) {
            try {
                $d = $this->source->get("/cards/{$id}");
            } catch (TcgdexNotFound) {
                $this->log("Skipping card with no detail: {$id}");

                continue;
            }
            $out[] = ['detail' => $this->pickDetail($d), 'setCode' => $setCode, 'setRelease' => $release];
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $d
     * @return Detail
     */
    private function pickDetail(array $d): array
    {
        $detail = [];
        foreach (['id', 'localId', 'name', 'image', 'category', 'stage', 'evolveFrom', 'trainerType', 'energyType', 'rarity', 'regulationMark', 'effect', 'abilities', 'attacks'] as $key) {
            if (array_key_exists($key, $d)) {
                $detail[$key] = $d[$key];
            }
        }
        $detail['set'] = ['id' => TcgdexPayload::required(TcgdexPayload::map($d, 'set'), 'id')];

        return $detail;
    }

    private function log(string $line): void
    {
        if ($this->log !== null) {
            ($this->log)($line);
        }
    }
}
