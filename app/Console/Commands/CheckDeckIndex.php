<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Catalog\Tcgdex\TcgdexPayload;
use App\Modules\Decks\Index\SetRules;
use App\Modules\Decks\Index\StandardIndex;
use App\Modules\Decks\Index\TcgdexNotFound;
use App\Modules\Decks\Index\TcgdexSource;
use Illuminate\Console\Command;
use JsonException;
use RuntimeException;

final class CheckDeckIndex extends Command
{
    protected $signature = 'decks:check-index';

    protected $description = 'Report tcgdex sets released since the last index build that the set rules do not cover (report only: it never rebuilds)';

    public function handle(StandardIndex $index): int
    {
        if (! $index->exists()) {
            $this->error('No index has been built yet: run decks:build-index first.');

            return self::FAILURE;
        }

        try {
            $meta = $index->meta();
            $known = $meta['sets'] ?? null;
            if ($known === null) {
                $this->error('index-meta.json has no list of seen sets: rebuild the index with decks:build-index.');

                return self::FAILURE;
            }

            $rules = SetRules::load(dirname($index->path()).'/'.SetRules::FILE);
            $source = TcgdexSource::fromConfig();
            $unknown = [];
            foreach ($source->fresh('/sets') as $brief) {
                $id = TcgdexPayload::required($brief, 'id');
                if (in_array($id, $known, true) || isset($rules[$id])) {
                    continue;
                }
                try {
                    $set = $source->fresh("/sets/{$id}");
                } catch (TcgdexNotFound) {
                    continue;
                }
                // tcgdex also lists Pokémon TCG Pocket (the mobile game); those are not the physical TCG.
                if (TcgdexPayload::string(TcgdexPayload::map($set, 'serie'), 'id') !== 'tcgp') {
                    $unknown[] = sprintf('%s (%s), released %s', $id, TcgdexPayload::scalar($set, 'name') ?? '?', TcgdexPayload::scalar($set, 'releaseDate') ?? 'unknown');
                }
            }
        } catch (RuntimeException|JsonException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($unknown === []) {
            $this->info('Every tcgdex set was seen at the last index build.');

            return self::SUCCESS;
        }

        $this->error('tcgdex has sets the deck index has not seen: '.implode('; ', $unknown));
        $this->line('Rebuild on a dev machine with `decks:build-index --fresh` (it re-reads the set list; a stale disk cache would hide the new set) and add a rule to set-rules.json if a set has no regulation marks.');

        return self::FAILURE;
    }
}
