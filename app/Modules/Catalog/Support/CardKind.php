<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The kind of card (Pokémon by stage, Trainer by kind, Energy), read from the
 * stored tcgdex payload. A key without a suffix ('trainer') is the whole group;
 * a card with no sub-kind listed here belongs to its group only.
 */
final class CardKind
{
    /** @var array<string, array{category: string, field: string, label: string, all: string, leaves: array<string, array{0: string, 1: string}>}> */
    private const GROUPS = [
        'pokemon' => [
            'category' => 'Pokemon', 'field' => 'stage', 'label' => 'Pokémon', 'all' => 'All Pokémon',
            'leaves' => [
                'pokemon-basic' => ['Basic', 'Basic Pokémon'],
                'pokemon-stage1' => ['Stage1', 'Stage 1 Pokémon'],
                'pokemon-stage2' => ['Stage2', 'Stage 2 Pokémon'],
            ],
        ],
        'trainer' => [
            'category' => 'Trainer', 'field' => 'trainerType', 'label' => 'Trainer', 'all' => 'All Trainers',
            'leaves' => [
                'trainer-supporter' => ['Supporter', 'Supporters'],
                'trainer-item' => ['Item', 'Items'],
                'trainer-tool' => ['Tool', 'Pokémon Tools'],
                'trainer-stadium' => ['Stadium', 'Stadiums'],
            ],
        ],
        'energy' => [
            'category' => 'Energy', 'field' => 'energyType', 'label' => 'Energy', 'all' => 'All Energy',
            'leaves' => [
                // tcgdex calls a Basic Energy "Normal".
                'energy-basic' => ['Normal', 'Basic Energy'],
                'energy-special' => ['Special', 'Special Energy'],
            ],
        ],
    ];

    /** @param  array<array-key, mixed>|null  $raw */
    public static function of(?array $raw): ?string
    {
        foreach (self::GROUPS as $key => $group) {
            if (($raw['category'] ?? null) !== $group['category']) {
                continue;
            }

            foreach ($group['leaves'] as $leaf => [$value]) {
                if (($raw[$group['field']] ?? null) === $value) {
                    return $leaf;
                }
            }

            return $key;
        }

        return null;
    }

    /**
     * The kinds these cards hold, as group label => key => option label. Empty
     * when they are all of one kind, since there is nothing to tell apart.
     *
     * @param  iterable<array<array-key, mixed>|null>  $payloads
     * @return array<string, array<string, string>>
     */
    public static function options(iterable $payloads): array
    {
        $held = [];
        foreach ($payloads as $raw) {
            $held[self::of($raw) ?? ''] = true;
        }

        if (count($held) < 2) {
            return [];
        }

        $options = [];
        foreach (self::GROUPS as $key => $group) {
            $leaves = array_filter($group['leaves'], fn (string $leaf) => isset($held[$leaf]), ARRAY_FILTER_USE_KEY);

            if ($leaves !== [] || isset($held[$key])) {
                $options[$group['label']] = [$key => $group['all']] + array_map(fn (array $leaf) => $leaf[1], $leaves);
            }
        }

        return $options;
    }

    /** @param  array<string, array<string, string>>  $options */
    public static function offers(array $options, string $key): bool
    {
        foreach ($options as $group) {
            if (isset($group[$key])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Narrows a query on cards to one kind.
     *
     * @param  Builder<covariant Model>  $query
     */
    public static function apply(Builder $query, string $key): void
    {
        foreach (self::GROUPS as $groupKey => $group) {
            if ($key === $groupKey) {
                $query->where('cards.raw->category', $group['category']);
            } elseif (isset($group['leaves'][$key])) {
                $query->where('cards.raw->category', $group['category'])
                    ->where("cards.raw->{$group['field']}", $group['leaves'][$key][0]);
            }
        }
    }
}
