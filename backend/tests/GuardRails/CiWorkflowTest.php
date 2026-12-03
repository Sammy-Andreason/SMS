<?php

declare(strict_types=1);

use Tests\Support\CiWorkflow;

/*
 * The CI workflow's schedule (C16, review M6, simplify #2 and #18): every night the money property runs with random
 * seeds (`composer test:nightly`, NIGHTLY=1 on MoneyPropertyTest), never excused and bounded in time; the backend
 * matrix and the mobile job skip the schedule (the mutation job may carry no `if`: MutationScopeTest). What is pinned
 * is the behaviour, not the file's wording.
 */

it('runs the money property with random seeds every night in CI, and only the nightly jobs on the schedule', function (): void {
    $workflow = CiWorkflow::load();
    /** @var array{scripts: array<string, list<string>>} $composer */
    $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);

    expect($workflow->triggers()['schedule'] ?? [])->not->toBeEmpty()
        ->and($workflow->hasJob('nightly'))->toBeTrue();
    $nightly = $workflow->job('nightly');

    // On the schedule only, bounded, never excused, and running the random-seed property.
    expect($nightly['if'] ?? null)->toBe("github.event_name == 'schedule'")
        ->and($nightly['timeout-minutes'] ?? null)->toBeInt()
        ->and($nightly)->not->toHaveKey('continue-on-error')
        ->and($workflow->excusedSteps('nightly'))->toBe([])
        ->and($workflow->stepsWith('nightly', 'uses', './.github/actions/backend-setup'))->not->toBeEmpty()
        ->and($workflow->stepsWith('nightly', 'run', 'composer test:nightly'))->not->toBeEmpty();

    // The script sets NIGHTLY and runs the property test.
    $script = implode(' ', $composer['scripts']['test:nightly'] ?? []);
    expect($script)->toContain('NIGHTLY=1', 'tests/Modules/Ledger/MoneyPropertyTest.php');

    // The jobs that a night with no change need not repeat skip the schedule.
    foreach (['backend', 'mobile'] as $job) {
        expect($workflow->job($job)['if'] ?? null)->toBe("github.event_name != 'schedule'", $job);
    }
});
