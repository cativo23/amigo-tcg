<?php

declare(strict_types=1);

use Laravel\Horizon\ProvisioningPlan;

test('the production supervisor does not balance across queues', function () {
    // Horizon builds one process pool per queue under balance
    // auto/simple, each floored at minProcesses=1, so with maxProcesses=2
    // a queue could be capped at a single worker no matter how much work
    // it had. Turning balancing off gives a single pool of workers that
    // each check the queues in list order: 'default' (emails, alerts, set
    // imports), then 'imports' (an import's per-card syncs), then
    // 'refresh' (the nightly catalog:refresh-prices drain). The drain's
    // jobs wait in place for their rate-limit slot, so 'refresh' stays
    // full all night and must come last or it would hold up the others.
    // Resolved through ProvisioningPlan (the same defaults+environment
    // merge Horizon itself uses), not the raw config array, so an override
    // that only exists at the 'defaults' level is actually exercised.
    $options = ProvisioningPlan::get('horizon')->optionsFor('production', 'supervisor-1');

    expect($options->balance)->toBe('off');
    expect($options->queue)->toBe('default,imports,refresh');
});

test('Horizon does not flag the refresh queue\'s wait time', function () {
    // The drain's jobs wait for their rate-limit slot inside the job, so
    // the refresh queue is expected to wait long every night.
    expect(config('horizon.waits'))->toHaveKey('redis:refresh', 0);
    expect(config('horizon.waits'))->toHaveKey('redis:default', 60);
});

test('Horizon keeps its recent and completed job records for the same few minutes', function () {
    // Every job leaves a record in Redis (about 3 kB each) until it is
    // trimmed, and the nightly price sync runs tens of thousands of them,
    // so the retention window is what sets how much memory Redis holds
    // once the drain is over. A completed job's record expires after
    // 'completed' minutes and the recent list drops ids whose record is
    // gone, so a longer 'recent' only makes the dashboard's count disagree
    // with the rows it lists.
    expect(config('horizon.trim.recent'))->toBe(15);
    expect(config('horizon.trim.completed'))->toBe(15);
});
