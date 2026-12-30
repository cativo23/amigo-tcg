<?php

declare(strict_types=1);

namespace App\Modules\Collection\Services;

use App\Modules\Collection\Models\MasterSet;
use App\Modules\Collection\Scopes\TenantScope;
use App\Support\Cast;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which sets a collector counts by print. Every method names the collector
 * and drops TenantScope, because a public page reads the choice of someone
 * other than whoever is signed in; callers that write pass the signed-in id,
 * never one the browser sent.
 */
final class MasterSets
{
    public function has(int $userId, int $setId): bool
    {
        return $this->of($userId)->where('set_id', $setId)->exists();
    }

    /** @return list<int> */
    public function setIds(int $userId): array
    {
        return array_values($this->of($userId)->orderBy('set_id')->pluck('set_id')
            ->map(fn (mixed $id): int => Cast::int($id))->all());
    }

    public function mark(int $userId, int $setId, bool $master): void
    {
        if ($master) {
            MasterSet::query()->insertOrIgnore([
                'user_id' => $userId, 'set_id' => $setId, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return;
        }

        $this->of($userId)->where('set_id', $setId)->delete();
    }

    /** @return Builder<MasterSet> */
    private function of(int $userId): Builder
    {
        return MasterSet::withoutGlobalScope(TenantScope::class)->where('user_id', $userId);
    }
}
