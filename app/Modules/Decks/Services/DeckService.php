<?php

declare(strict_types=1);

namespace App\Modules\Decks\Services;

use App\Modules\Collection\Scopes\TenantScope;
use App\Modules\Decks\Models\Deck;
use App\Modules\Decks\Models\DeckCard;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The signed-in user's decks. Every query goes through `Deck`, whose scope
 * matches only the owner's rows, so a foreign id behaves like a missing one.
 *
 * @phpstan-type CardEntry array{s: string, c: string, q: int}
 * @phpstan-type AccountDeck array{id: string, name: string, cards: list<CardEntry>, updatedAt: string}
 */
final class DeckService
{
    /** @return Collection<int, Deck> newest edit first */
    public function list(): Collection
    {
        return Deck::query()->with(['cards' => fn ($q) => $q->orderBy('id')])->orderByDesc('updated_at')->orderByDesc('id')->get();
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
            $deck = Deck::query()->where('client_id', $clientId)->lockForUpdate()->first();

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

    public function delete(string $clientId): void
    {
        $deck = Deck::query()->where('client_id', $clientId)->first();
        if ($deck === null) {
            throw new NotFoundHttpException;
        }
        $deck->delete();
    }

    /** @return AccountDeck */
    public static function present(Deck $deck): array
    {
        return [
            'id' => $deck->client_id,
            'name' => $deck->name,
            'cards' => array_values($deck->cards->sortBy('id')->map(fn (DeckCard $card): array => ['s' => $card->set_code, 'c' => $card->number, 'q' => $card->quantity])->all()),
            'updatedAt' => $deck->updated_at->copy()->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ];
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
        $max = (int) config('decks.limits.decks');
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
