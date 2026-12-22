<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

/**
 * Pins the contract between ci.yml, branch protection (required checks
 * audit, test, image) and auto-release.yml (which waits on the push-run
 * check named "test"). GitHub evaluates the expressions; these tests only
 * hold the shape that contract depends on.
 *
 * @return array<string, mixed>
 */
function ciWorkflow(): array
{
    return Yaml::parseFile(dirname(__DIR__, 3).'/.github/workflows/ci.yml');
}

/**
 * @param  array<string, mixed>  $workflow
 * @return array<string, mixed>
 */
function ciTriggers(array $workflow): array
{
    // YAML 1.1 reads a bare `on` key as boolean true.
    return $workflow['on'] ?? $workflow[1];
}

/**
 * @return list<array<string, mixed>>
 */
function ciSteps(string $job): array
{
    return ciWorkflow()['jobs'][$job]['steps'];
}

test('the CI workflow still defines the required checks audit, test and image under those names', function (string $job) {
    $jobs = ciWorkflow()['jobs'];

    expect($jobs)->toHaveKey($job)
        ->and($jobs[$job])->not->toHaveKey('name');
})->with(['audit', 'test', 'image']);

test('the CI workflow has no workflow-level path or branch filters', function (string $event) {
    $trigger = ciTriggers(ciWorkflow())[$event];

    expect($trigger)->not->toHaveKeys(['paths', 'paths-ignore', 'branches-ignore']);
})->with(['push', 'pull_request']);

test('the CI workflow runs on push to master and on pull requests to master', function () {
    $triggers = ciTriggers(ciWorkflow());

    expect($triggers['push']['branches'])->toBe(['master'])
        ->and($triggers['pull_request']['branches'])->toBe(['master']);
});

test('auto-release waits on the check named test', function () {
    $autoRelease = file_get_contents(dirname(__DIR__, 3).'/.github/workflows/auto-release.yml');

    expect($autoRelease)->toContain('select(.name=="test")');
});

test('test and image skip same-repo release pull requests only', function (string $job) {
    $condition = ciWorkflow()['jobs'][$job]['if'] ?? '';

    expect($condition)
        ->toContain("github.event_name != 'pull_request'")
        ->toContain('github.event.pull_request.head.repo.full_name != github.repository')
        ->toContain("!startsWith(github.head_ref, 'release/')");
})->with(['test', 'image']);

test('audit is never skipped', function () {
    expect(ciWorkflow()['jobs']['audit'])->not->toHaveKey('if');
});

test('a push event never skips test', function () {
    $condition = ciWorkflow()['jobs']['test']['if'] ?? '';

    expect($condition)->toStartWith("github.event_name != 'pull_request'");
});

test('the release prefix is the one auto-release acts on', function () {
    $autoRelease = file_get_contents(dirname(__DIR__, 3).'/.github/workflows/auto-release.yml');
    $ci = file_get_contents(dirname(__DIR__, 3).'/.github/workflows/ci.yml');

    expect($autoRelease)->toContain("startsWith(github.event.pull_request.head.ref, 'release/')")
        ->and($ci)->toContain("startsWith(github.head_ref, 'release/')");
});

test('the image job retries the build once and the retry is the one that can fail the job', function () {
    $steps = ciSteps('image');
    $builds = array_values(array_filter(
        $steps,
        fn (array $step) => str_starts_with($step['uses'] ?? '', 'docker/build-push-action@'),
    ));

    expect($builds)->toHaveCount(2)
        ->and($builds[0])->toHaveKey('id')
        ->and($builds[0]['continue-on-error'])->toBeTrue()
        ->and($builds[1]['if'])->toContain('steps.'.$builds[0]['id'].".outcome == 'failure'")
        ->and($builds[1])->not->toHaveKey('continue-on-error')
        ->and($builds[1]['with'])->toBe($builds[0]['with']);
});

test('master push runs are never cancelled in progress', function () {
    $cancel = ciWorkflow()['concurrency']['cancel-in-progress'];

    expect($cancel)->toBe('${{ github.event_name == \'pull_request\' }}');
});
