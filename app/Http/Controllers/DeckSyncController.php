<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Decks\SaveDeckRequest;
use App\Http\Requests\Decks\SyncDecksRequest;
use App\Modules\Decks\Models\Deck;
use App\Modules\Decks\Services\DeckService;
use Illuminate\Http\JsonResponse;

/** The signed-in user's decks as JSON, for the browser's account mode. */
final class DeckSyncController extends Controller
{
    public function __construct(private readonly DeckService $decks) {}

    public function index(): JsonResponse
    {
        return response()->json(['decks' => $this->decks->list()->map(fn (Deck $deck): array => DeckService::present($deck))->all()]);
    }

    public function upsert(SaveDeckRequest $request, string $id): JsonResponse
    {
        $deck = $request->deck();

        return response()->json(DeckService::present($this->decks->save($id, $deck['name'], $deck['cards'])));
    }

    public function sync(SyncDecksRequest $request): JsonResponse
    {
        return response()->json($this->decks->sync($request->decks()));
    }

    public function destroy(string $id): JsonResponse
    {
        $this->decks->delete($id);

        return response()->json(['deleted' => true]);
    }
}
