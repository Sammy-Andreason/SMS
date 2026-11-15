<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;
use Tests\Support\MutationScope;

it('keeps at least the scope the plan has reached', function (): void {
    // A ratchet: later tasks add their namespaces (B4, B5, C5a, C7a, C16), and none is taken out again.
    expect(MutationScope::NAMESPACES)->toContain('App\Platform\Money');
});

it('takes in every module\'s Posting and Calculation directory, and the ledger\'s Verify', function (): void {
    // Where money is worked out or posted (plan, Global Constraints): a new one joins the scope in the task that adds it.
    expect(MutationScope::missingMoneyDirectories())->toBe([])
        ->and(MutationScope::missingMoneyDirectories(['app/Modules/Payables/Posting', 'app/Modules/Fees/Posting', 'app/Modules/Fees/Calculation', 'app/Modules/Ledger/Posting']))
        ->toBe(['App\Modules\Payables\Posting'])
        ->and(MutationScope::missingMoneyDirectories(['app/Modules/Fees/Calculation', 'app/Modules/Payables/Calculation']))
        ->toBe(['App\Modules\Payables\Calculation']);
});

it('mutates every namespace in the declared scope, at a score of 100', function (): void {
    $arguments = MutationScope::pestArguments('/tmp/clover.xml');
    $paths = array_merge(...array_map(
        fn (string $argument): array => explode(',', substr($argument, strlen('--path='))),
        array_values(array_filter($arguments, fn (string $argument): bool => str_starts_with($argument, '--path='))),
    ));

    expect($paths)->toBe(array_map(MutationScope::path(...), MutationScope::NAMESPACES))
        ->and($arguments)->toContain('--mutate', '--parallel', '--min=100', '--covered-only', '--coverage-clover=/tmp/clover.xml');

    foreach (MutationScope::NAMESPACES as $namespace) {
        expect(MutationScope::classFiles($namespace))->not->toBeEmpty($namespace);
    }
});

it('finds a file in scope that no test executed', function (): void {
    // Clover XML with one file per entry of $hits: path relative to backend/ => line => hit count.
    $cloverOf = function (array $hits): string {
        $files = '';
        /** @var array<string, array<int, int>> $hits */
        foreach ($hits as $path => $counts) {
            $lines = implode('', array_map(fn (int $count, int $line): string => "<line num=\"{$line}\" type=\"stmt\" count=\"{$count}\"/>", $counts, array_keys($counts)));
            $files .= '<file name="'.base_path($path).'">'.$lines.'</file>';
        }

        return "<?xml version=\"1.0\"?><coverage><project>{$files}</project></coverage>";
    };
    $files = array_merge(...array_map(MutationScope::classFiles(...), MutationScope::NAMESPACES));
    [$first, $second] = $files;
    $executed = array_fill_keys($files, [10 => 1, 11 => 0]);

    expect(MutationScope::unexecutedFiles($cloverOf($executed)))->toBe([])
        // --covered-only makes no mutant on a line no test ran, so a file nothing ran would pass unseen.
        ->and(MutationScope::unexecutedFiles($cloverOf([...$executed, $first => [10 => 0, 11 => 0]])))->toBe([$first])
        ->and(MutationScope::unexecutedFiles($cloverOf(array_diff_key($executed, [$second => true]))))->toBe([$second]);
});

it('runs composer mutate in CI with a coverage driver, and lets nothing skip or excuse it', function (): void {
    /** @var array{jobs: array<string, array<string, mixed>>} $workflow */
    $workflow = Yaml::parseFile(base_path('../.github/workflows/ci.yml'));
    /** @var array{runs: array{steps: list<array{uses?: string, with?: array<string, string>}>}} $setup */
    $setup = Yaml::parseFile(base_path('../.github/actions/backend-setup/action.yml'));
    /** @var array{scripts: array<string, list<string>>} $composer */
    $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);

    expect($workflow['jobs'])->toHaveKey('mutation');
    $job = $workflow['jobs']['mutation'];
    /** @var list<array{uses?: string, run?: string, if?: mixed, continue-on-error?: mixed, with?: array<string, string>}> $steps */
    $steps = $job['steps'];

    expect($job)->not->toHaveKey('if')
        ->and($job)->not->toHaveKey('continue-on-error')
        ->and(array_filter($steps, fn (array $step): bool => array_key_exists('if', $step) || array_key_exists('continue-on-error', $step)))->toBe([])
        ->and(array_filter($steps, fn (array $step): bool => ($step['uses'] ?? null) === './.github/actions/backend-setup' && ($step['with']['coverage'] ?? null) === 'pcov'))->toHaveCount(1)
        ->and(array_filter($steps, fn (array $step): bool => ($step['run'] ?? null) === 'composer mutate'))->toHaveCount(1)
        ->and(array_filter($setup['runs']['steps'], fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'shivammathur/setup-php') && ($step['with']['coverage'] ?? null) === '${{ inputs.coverage }}'))->toHaveCount(1)
        ->and($composer['scripts']['mutate'])->toBe(['@test-db', '@php bin/mutate.php @additional_args']);
});
