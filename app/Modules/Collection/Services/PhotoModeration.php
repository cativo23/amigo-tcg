<?php

declare(strict_types=1);

namespace App\Modules\Collection\Services;

use App\Models\ModerationAction;
use App\Models\User;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Models\PhotoReport;
use App\Modules\Collection\Scopes\TenantScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Staff decisions on a reported photo. Every open report on the copy is
 * decided together. Removal clears the copy's photo and logs it for the
 * owner inside one transaction, and deletes the file only after it
 * commits, so a failure never leaves a copy pointing at a missing file.
 */
final class PhotoModeration
{
    /**
     * Removes the photo the open reports are about. Returns false, and
     * changes nothing, when the copy now carries a different photo (or none)
     * than every open report saw: removing would hit a photo nobody reported.
     */
    public function remove(CollectionItem $item, User $actor): bool
    {
        $removedPath = DB::transaction(function () use ($item, $actor): ?string {
            $locked = CollectionItem::query()->lockForUpdate()->find($item->id);

            if ($locked === null || $locked->photo_path === null || ! $this->reportedPhotoIsCurrent($locked)) {
                return null;
            }

            $path = (string) $locked->photo_path;
            $locked->update(['photo_path' => null]);
            $this->decide($locked, $actor, PhotoReport::REMOVED);

            ModerationAction::create([
                'actor_id' => $actor->id,
                'member_id' => $this->ownerId($locked),
                'action' => 'photo_removed',
            ]);

            return $path;
        });

        if ($removedPath === null) {
            return false;
        }

        Storage::disk('collection-photos')->delete($removedPath);

        return true;
    }

    public function dismiss(CollectionItem $item, User $actor): void
    {
        $this->decide($item, $actor, PhotoReport::DISMISSED);
    }

    /** Whether the copy still carries the photo its open reports were made about. */
    public function reportedPhotoIsCurrent(CollectionItem $item): bool
    {
        return $item->photo_path !== null
            && $item->photoReports()->open()->where('photo_path', $item->photo_path)->exists();
    }

    private function decide(CollectionItem $item, User $actor, string $resolution): void
    {
        $item->photoReports()->open()->update([
            'resolved_at' => now(),
            'resolved_by' => $actor->id,
            'resolution' => $resolution,
        ]);
    }

    private function ownerId(CollectionItem $item): int
    {
        // Staff act on someone else's collection, which the tenant scope hides.
        return (int) Collection::withoutGlobalScope(TenantScope::class)
            ->whereKey($item->collection_id)
            ->value('user_id');
    }
}
