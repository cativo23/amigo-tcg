<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Decks\Index\IndexBuilder;
use App\Modules\Decks\Index\SetRules;
use App\Modules\Decks\Index\StandardIndex;
use App\Modules\Decks\Index\TcgdexSource;
use Illuminate\Console\Command;
use JsonException;
use RuntimeException;

final class BuildDeckIndex extends Command
{
    protected $signature = 'decks:build-index
        {--cache= : A tcgdex cache folder to use instead of the default}
        {--fresh : Re-read the set list and every set from tcgdex instead of the cache (card details stay cached)}';

    protected $description = 'Rebuild the Standard card index the deck builder reads, from tcgdex (a dev-machine job: thousands of requests, disk-cached)';

    public function handle(StandardIndex $index): int
    {
        $cache = $this->option('cache');

        try {
            $rules = SetRules::load(dirname($index->path()).'/'.SetRules::FILE);
            $builder = new IndexBuilder(
                TcgdexSource::fromConfig(is_string($cache) && $cache !== '' ? $cache : null),
                fn (string $line) => str_starts_with($line, 'Skipping') ? $this->warn($line) : $this->line($line),
            );
            $today = now()->utc()->toDateString();
            $built = $builder->build($rules, $today, (bool) $this->option('fresh'));
        } catch (RuntimeException|JsonException $e) {
            // Nothing is written on a failure: the committed index stays as it was.
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $index->write($built['json'], $today, $built['hash'], $built['count'], $built['sets']);

        $this->info(sprintf(
            'Wrote %d cards, %d KB raw, %d KB gzip, hash %s',
            $built['count'],
            intdiv(strlen($built['json']), 1024),
            intdiv(strlen((string) gzencode($built['json'])), 1024),
            $built['hash'],
        ));

        return self::SUCCESS;
    }
}
