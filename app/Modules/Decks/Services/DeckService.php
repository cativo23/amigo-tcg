<?php

declare(strict_types=1);

namespace App\Modules\Decks\Services;

use App\Models\User;
use App\Modules\Collection\Scopes\TenantScope;
use App\Modules\Decks\Http\DeckPayload;
use App\Modules\Decks\Models\Deck;
use App\Modules\Decks\Models\DeckCard;
use App\Modules\Decks\Rules\DeckSyncMerge;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The signed-in user's decks. Every query goes through `Deck`, whose scope
 * matches only the owner's rows, so a foreign id behaves like a missing one.
 *
 * @phpstan-type CardEntry array{s: string, c: string, q: int}
 * @phpstan-type AccountDeck array{id: string, name: string, cards: list<CardEntry>, updatedAt: string}
 * @phpstan-type Report array{added: list<string>, earlierCopies: list<array{id: string, copyOf: string}>, unchanged: list<string>, movedIds: array<string, string>}
 *
 * @phpstan-import-type SyncDeck from DeckSyncMerge
 */
final class DeckService
{
    /** @return list<AccountDeck> newest edit first */
    public function accountDecks(): array
    {
        return $this->withCards($this->ownDecks());
    }

    /**
     * Creates the deck under the browser's id, or replaces the cards and name of the one the user owns. A
     * repeat with the same content writes nothing, so the edit time only moves when the deck does.
     *
     * @param  list<CardEntry>  $cards
     */
    public function save(string $clientId, string $name, array $cards): Deck
    {
        return DB::transaction(function () use ($clientId, $name, $cards): Deck {
            $this->lockUser();
            $deck = Deck::query()->where('client_id', $clientId)->first();

            if ($deck === null) {
                $this->assertIdFree($clientId);
                $this->assertRoomForAnother();
                $deck = Deck::create(['user_id' => (int) auth()->id(), 'client_id' => $clientId, 'name' => $name]);
                $this->writeCards($deck, $cards);

                return $deck->load('cards');
            }

            if ($deck->name === $name && $this->cardsOf($deck) === $this->normalized($cards)) {
                return $deck->load('cards');
            }

            $deck->forceFill(['name' => $name])->save();
            $deck->touch();
            $deck->cards()->delete();
            $this->writeCards($deck, $cards);

            return $deck->load('cards');
        });
    }

    /**
     * Merges the browser's decks into the account (DeckSyncMerge) in one transaction, with the user's row
     * locked so two syncs from one account run one after the other. A deck whose id another account holds
     * is added under a new id, so nothing is lost and nothing about the other deck shows.
     *
     * @param  list<SyncDeck>  $sent
     * @return array{decks: list<AccountDeck>, report: Report}
     */
    public function sync(array $sent): array
    {
        return DB::transaction(function () use ($sent): array {
            $this->lockUser();

            $own = $this->ownDecks();
            $owned = $own->pluck('client_id')->flip()->all();
            $moved = [];
            foreach ($sent as $i => $deck) {
                if (! isset($owned[$deck['id']]) && Deck::withoutGlobalScope(TenantScope::class)->where('client_id', $deck['id'])->exists()) {
                    $moved[$deck['id']] = $this->newId();
                    $sent[$i]['id'] = $moved[$deck['id']];
                }
            }

            $server = $this->withCards($own);
            $plan = DeckSyncMerge::plan($server, $sent, CarbonImmutable::now(), fn (): string => $this->newId());

            $max = DeckPayload::limit('decks');
            if (DeckSyncMerge::totalAfter($server, $plan) > $max) {
                throw ValidationException::withMessages(['decks' => "An account holds at most {$max} decks. Delete some first, then add these."]);
            }

            foreach ([...$plan['add'], ...$plan['copies']] as $deck) {
                $created = (new Deck)->forceFill([
                    'user_id' => (int) auth()->id(),
                    'client_id' => $deck['id'],
                    'name' => $deck['name'],
                    'updated_at' => CarbonImmutable::parse($deck['updatedAt']),
                ]);
                $created->save();
                $this->writeCards($created, $deck['cards']);
            }
            foreach ($plan['update'] as $deck) {
                $existing = $own->firstWhere('client_id', $deck['id']);
                if (! $existing instanceof Deck) {
                    continue;
                }
                $existing->cards()->delete();
                $this->writeCards($existing, $deck['cards']);
                $existing->forceFill(['name' => $deck['name'], 'updated_at' => CarbonImmutable::parse($deck['updatedAt'])])->save();
            }

            return [
                'decks' => $this->accountDecks(),
                'report' => [
                    'added' => array_column($plan['add'], 'id'),
                    'earlierCopies' => array_map(fn (array $c): array => ['id' => $c['id'], 'copyOf' => $c['copyOf']], $plan['copies']),
                    'unchanged' => $plan['unchanged'],
                    'movedIds' => $moved,
                ],
            ];
        });
    }

    public function delete(string $clientId): void
    {
        DB::transaction(function () use ($clientId): void {
            $this->lockUser();
            $deck = Deck::query()->where('client_id', $clientId)->first();
            if ($deck === null) {
                throw new NotFoundHttpException;
            }
            $deck->delete();
        });
    }

    /**
     * Every write of one account runs after the other: the deck cap is counted, and a new id is checked,
     * with no other save, delete or sync of that account in between.
     */
    private function lockUser(): void
    {
        User::query()->whereKey(auth()->id())->lockForUpdate()->first();
    }

    /** @return AccountDeck */
    public static function present(Deck $deck): array
    {
        return [
            'id' => $deck->client_id,
            'name' => $deck->name,
            'cards' => array_values($deck->cards->sortBy('id')->map(fn (DeckCard $card): array => ['s' => $card->set_code, 'c' => $card->number, 'q' => $card->quantity])->all()),
            'updatedAt' => self::stamp($deck),
        ];
    }

    /** The edit time the way the browser writes it (`toISOString()`: milliseconds, UTC). */
    private static function stamp(Deck $deck): string
    {
        return $deck->updated_at->copy()->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    /** @return Collection<int, Deck> the user's decks without their cards, newest edit first */
    private function ownDecks(): Collection
    {
        return Deck::query()->orderByDesc('updated_at')->orderByDesc('id')->get(['id', 'client_id', 'name', 'updated_at']);
    }

    /**
     * The decks with their cards, read as plain rows for the decks' own ids, so a cards row is only ever
     * reached through a deck the scope already let through.
     *
     * @param  Collection<int, Deck>  $decks
     * @return list<AccountDeck>
     */
    private function withCards(Collection $decks): array
    {
        $byDeck = [];
        $rows = DB::table('deck_cards')->whereIn('deck_id', $decks->modelKeys())->orderBy('id')->get(['deck_id', 'set_code', 'number', 'quantity']);
        foreach ($rows as $row) {
            $byDeck[(int) $row->deck_id][] = ['s' => (string) $row->set_code, 'c' => (string) $row->number, 'q' => (int) $row->quantity];
        }

        return array_values($decks->map(fn (Deck $deck): array => [
            'id' => $deck->client_id,
            'name' => $deck->name,
            'cards' => $byDeck[$deck->id] ?? [],
            'updatedAt' => self::stamp($deck),
        ])->all());
    }

    /** 12 url-safe characters, like the browser's ids, never one already taken. */
    private function newId(): string
    {
        do {
            $id = Str::random(12);
        } while (Deck::withoutGlobalScope(TenantScope::class)->where('client_id', $id)->exists());

        return $id;
    }

    /** An id another user owns is indistinguishable from a missing deck. */
    private function assertIdFree(string $clientId): void
    {
        if (Deck::withoutGlobalScope(TenantScope::class)->where('client_id', $clientId)->exists()) {
            throw new NotFoundHttpException;
        }
    }

    private function assertRoomForAnother(): void
    {
        $max = DeckPayload::limit('decks');
        if (Deck::query()->count() >= $max) {
            throw ValidationException::withMessages(['deck' => "An account holds at most {$max} decks. Delete one first."]);
        }
    }

    /** @param  list<CardEntry>  $cards */
    private function writeCards(Deck $deck, array $cards): void
    {
        $now = now();
        DeckCard::insert(array_map(fn (array $card): array => [
            'deck_id' => $deck->id,
            'set_code' => $card['s'],
            'number' => $card['c'],
            'quantity' => (int) $card['q'],
            'created_at' => $now,
            'updated_at' => $now,
        ], $cards));
    }

    /**
     * @param  list<CardEntry>  $cards
     * @return list<string>
     */
    private function normalized(array $cards): array
    {
        $rows = array_map(fn (array $card): string => $card['s']."\0".$card['c']."\0".(int) $card['q'], $cards);
        sort($rows);

        return $rows;
    }

    /** @return list<string> */
    private function cardsOf(Deck $deck): array
    {
        return $this->normalized(array_values($deck->cards()->get()->map(fn (DeckCard $c): array => ['s' => $c->set_code, 'c' => $c->number, 'q' => $c->quantity])->all()));
    }
}
