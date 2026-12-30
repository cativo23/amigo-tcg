<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use App\Modules\Collection\Models\Collection;
use App\Modules\Collection\Models\CollectionItem;
use App\Modules\Collection\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Platform-wide counts for the owner, read from the existing tables. The demo
 * account is left out of every figure. Days are UTC.
 */
final class OwnerStats
{
    public const DAYS = 30;

    public function members(): int
    {
        return $this->people()->count();
    }

    public function verified(): int
    {
        return $this->people()->whereNotNull('email_verified_at')->count();
    }

    /** Public collections a visitor can open: a suspended member's page is hidden. */
    public function publicCollections(): int
    {
        return Collection::withoutGlobalScope(TenantScope::class)
            ->where('is_public', true)
            ->whereIn('user_id', $this->people()->whereNull('suspended_at')->select('id'))
            ->count();
    }

    /**
     * Sign-ups and new collection entries for each of the last DAYS days,
     * newest first. An entry is a collection row by the day it was created, so
     * further copies added to it and removed rows are not counted.
     *
     * @return list<array{day: string, signups: int, entries: int}>
     */
    public function daily(): array
    {
        $since = now()->utc()->startOfDay()->subDays(self::DAYS - 1);

        $signups = $this->perDay($this->people()->where('created_at', '>=', $since));
        $entries = $this->perDay(CollectionItem::query()
            ->where('created_at', '>=', $since)
            ->whereIn('collection_id', Collection::withoutGlobalScope(TenantScope::class)
                ->whereIn('user_id', $this->people()->select('id'))
                ->select('id')));

        $days = [];
        for ($ago = 0; $ago < self::DAYS; $ago++) {
            $day = now()->utc()->subDays($ago)->toDateString();
            $days[] = ['day' => $day, 'signups' => $signups[$day] ?? 0, 'entries' => $entries[$day] ?? 0];
        }

        return $days;
    }

    /** @return Builder<User> */
    private function people(): Builder
    {
        return User::query()->where('email', '!=', config()->string('amigotcg.demo.email'));
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return array<string, int> UTC date => rows created that day
     */
    private function perDay(Builder $query): array
    {
        $counts = [];
        foreach ($query->toBase()->selectRaw('date(created_at) as day, count(*) as total')->groupByRaw('date(created_at)')->get() as $row) {
            $counts[Cast::string($row->day)] = Cast::int($row->total);
        }

        return $counts;
    }
}
