<?php

declare(strict_types=1);

use App\Modules\Decks\Rules\DeckRules;
use App\Modules\Decks\Rules\DeckValidator;
use App\Modules\Decks\Rules\Fold;
use App\Modules\Decks\Rules\TcgLiveParser;
use Tests\Support\DeckVectors as V;

// differential.json is generated once from Decklist's TypeScript over seeded random inputs
// (the seed and counts are in its header). Every case must agree.

function differential(): array
{
    static $data = null;

    return $data ??= V::json('differential.json');
}

function goldenLookup(): Closure
{
    static $map = null;
    $map ??= collect(V::goldenCards())->keyBy(fn ($c) => $c['s'].'-'.$c['c'])->all();

    return fn (string $s, string $c): ?array => $map["{$s}-{$c}"] ?? null;
}

it('records the seed and sizes of the differential run', function () {
    $d = differential();

    expect($d['seed'])->toBeInt()
        ->and($d['counts']['fold'])->toBe(count($d['fold']))
        ->and($d['counts']['decks'])->toBe(count($d['decks']))
        ->and($d['counts']['texts'])->toBe(count($d['texts']))
        ->and($d['counts']['decks'])->toBeGreaterThanOrEqual(100);
});

it('the PHP rules agree with the TypeScript rules on generated names', function () {
    $mismatches = [];
    foreach (differential()['fold'] as $i => $case) {
        if (Fold::fold($case['input']) !== $case['expected']) {
            $mismatches[] = ['case' => $i, 'input' => $case['input'], 'expected' => $case['expected'], 'actual' => Fold::fold($case['input'])];
        }
    }

    expect($mismatches)->toBe([]);
});

it('the PHP rules agree with the TypeScript rules on generated decks', function () {
    $lookup = goldenLookup();
    $mismatches = [];
    foreach (differential()['decks'] as $i => $case) {
        $issues = DeckValidator::validate($case['deck'], $lookup);
        if (V::canonical($issues) !== V::canonical($case['issues'])) {
            $mismatches[] = ['case' => $i, 'what' => 'validate'];
        }

        $edited = DeckRules::normalizeDeck($case['deck']);
        foreach ($case['ops'] as $op) {
            $edited = match ($op['op']) {
                'add' => DeckRules::addCard($edited, $lookup($op['s'], $op['c']), $lookup)['deck'],
                'removeOne' => DeckRules::removeOne($edited, $op['s'], $op['c']),
                'removeAll' => DeckRules::removeAll($edited, $op['s'], $op['c']),
                'setQuantity' => DeckRules::setQuantity($edited, $op['s'], $op['c'], $op['wanted'], $lookup)['deck'],
            };
        }
        if (V::canonical($edited) !== V::canonical($case['edited'])) {
            $mismatches[] = ['case' => $i, 'what' => 'edit session'];
        }
    }

    expect($mismatches)->toBe([]);
});

it('the PHP importer agrees with the TypeScript importer on generated texts', function () {
    $mismatches = [];
    foreach (differential()['texts'] as $i => $case) {
        $preview = TcgLiveParser::parse($case['text'], V::goldenCards());
        $preview['lines'] = array_map(function (array $line): array {
            if (isset($line['card'])) {
                $line['card'] = $line['card']['s'].'-'.$line['card']['c'];
            }

            return $line;
        }, $preview['lines']);

        if (V::canonical($preview) !== V::canonical($case['expected'])) {
            $mismatches[] = ['case' => $i, 'text' => $case['text']];
        }
    }

    expect($mismatches)->toBe([]);
});
