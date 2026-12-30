<?php

declare(strict_types=1);

namespace App\Livewire\Staff;

use App\Models\User;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Models\PhotoReport;
use App\Modules\Collection\Scopes\TenantScope;
use App\Modules\Collection\Services\PhotoModeration;
use DateTimeInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Where staff act on photo reports: each reported photo once, with every
 * open report about it, and Remove photo or Dismiss. The emails the terms
 * promise (to the owner on removal, to a reporter who left an address) are
 * written by hand, so the page shows who to write to and keeps each decision
 * listed, with a Notified mark, until its reports are pruned.
 */
#[Layout('layouts.app')]
final class PhotoReports extends Component
{
    #[Locked]
    public ?int $removingItemId = null;

    public string $notice = '';

    public function mount(): void
    {
        Gate::authorize('manage-members');
    }

    public function confirmRemove(int $itemId): void
    {
        Gate::authorize('manage-members');
        $this->removingItemId = $itemId;
    }

    public function cancelRemove(): void
    {
        $this->removingItemId = null;
    }

    public function remove(PhotoModeration $moderation): void
    {
        Gate::authorize('manage-members');
        $item = $this->removingItemId !== null ? CollectionItem::find($this->removingItemId) : null;
        $this->removingItemId = null;

        if ($item === null) {
            $this->notice = 'That photo is already gone with its copy.';

            return;
        }

        if ($item->photo_path === null) {
            // The owner removed it first: nothing to delete, the reports are settled.
            $moderation->dismiss($item, $this->actor());
            $this->notice = 'The owner had already removed that photo; its reports are closed.';

            return;
        }

        if (! $moderation->remove($item, $this->actor())) {
            $this->addError('reports', 'That photo was replaced since it was reported. Dismiss the reports instead.');

            return;
        }

        $this->notice = 'Photo removed. Email the owner and any reporter who left an address.';
    }

    public function dismiss(int $itemId, PhotoModeration $moderation): void
    {
        Gate::authorize('manage-members');
        $item = CollectionItem::find($itemId);

        if ($item !== null) {
            $moderation->dismiss($item, $this->actor());
            $this->notice = 'Reports dismissed.';
        }
    }

    /** Flips the Notified mark on every report decided together with this one. */
    public function toggleNotified(int $reportId): void
    {
        Gate::authorize('manage-members');
        $report = PhotoReport::query()->whereNotNull('resolved_at')->find($reportId);

        if ($report === null) {
            return;
        }

        PhotoReport::query()
            ->where('collection_item_id', $report->collection_item_id)
            ->where('resolved_at', $report->resolved_at)
            ->update(['notified_at' => $report->notified_at === null ? now() : null]);
    }

    private function actor(): User
    {
        /** @var User */
        return auth()->user();
    }

    public function render(): View
    {
        $open = PhotoReport::query()->open()->oldest()->orderBy('id')->get();
        $decided = PhotoReport::query()
            ->whereNotNull('resolved_at')
            ->where('resolved_at', '>=', now()->subDays(config()->integer('amigotcg.moderation.keep_days')))
            ->latest('resolved_at')
            ->orderBy('id')
            ->get();

        $items = CollectionItem::query()
            ->with('card.set')
            ->whereIn('id', $open->pluck('collection_item_id')->merge($decided->pluck('collection_item_id'))->unique())
            ->get()
            ->keyBy('id');
        // Staff read other members' collections, which the tenant scope hides.
        /** @var SupportCollection<int, int> $ownerOf collections.id and collections.user_id are integer columns */
        $ownerOf = Collection::withoutGlobalScope(TenantScope::class)
            ->whereIn('id', $items->pluck('collection_id'))
            ->pluck('user_id', 'id');
        $owners = User::query()->whereIn('id', $ownerOf->values())->get()->keyBy('id');

        $entry = function (SupportCollection $reports) use ($items, $owners, $ownerOf): array {
            /** @var PhotoReport $first */
            $first = $reports->first();
            $item = $items->get($first->collection_item_id);
            $owner = $item !== null ? $owners->get($ownerOf->get($item->collection_id)) : null;

            return [
                'item' => $item,
                'owner' => $owner,
                'reports' => $reports,
                'photoUrl' => $item?->photo_path !== null
                    ? Storage::disk('collection-photos')->url((string) $item->photo_path)
                    : null,
                'replaced' => $item?->photo_path !== null && $reports->every(fn (PhotoReport $r) => $r->photo_path !== $item->photo_path),
                'cardUrl' => $item !== null && $owner !== null
                    ? route('gallery.card', ['username' => $owner->username, 'setTcgdexId' => $item->card->set->tcgdex_id, 'localId' => $item->card->local_id])
                    : null,
            ];
        };

        return view('livewire.staff.photo-reports', [
            'open' => $open->groupBy('collection_item_id')
                ->map($entry)
                ->sortBy(function (array $e): array {
                    $oldest = $e['reports']->min('created_at');

                    return [
                        $e['reports']->contains('reason', 'minor') ? 0 : 1,
                        $oldest instanceof DateTimeInterface ? $oldest->getTimestamp() : null,
                    ];
                })
                ->values(),
            'decided' => $decided->groupBy(fn (PhotoReport $r) => $r->collection_item_id.'|'.$r->resolved_at?->toIso8601String())
                ->map($entry)
                ->values(),
            'removing' => $this->removingItemId,
            'reasons' => PhotoReport::REASONS,
        ]);
    }
}
