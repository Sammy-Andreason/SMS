<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;
use Pest\Mutate\Support\Configuration\CliConfiguration;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\CiWorkflow;
use Tests\Support\MutationScope;

it('keeps at least the scope the plan has reached', function (): void {
    // A ratchet: later tasks add their namespaces (B4, B5, C5a, C7a, C16), and none is taken out again.
    expect(MutationScope::NAMESPACES)->toContain('App\Platform\Money')
        // C16: the whole of the fees arithmetic and the fee posting recipes (design 10.3), every mutant killed.
        ->and(MutationScope::NAMESPACES)->toContain('App\Modules\Fees\Calculation', 'App\Modules\Fees\Posting');
});

it('takes in every module\'s Posting and Calculation directory, and the ledger\'s Verify', function (): void {
    // Where money is worked out or posted (plan, Global Constraints): a new one joins the scope in the task that adds it.
    expect(MutationScope::missingMoneyDirectories())->toBe([])
        // A directory not yet in scope is reported (Banking's Calculation, made in F2 or later); Banking's Posting joined in F1.
        ->and(MutationScope::missingMoneyDirectories(['app/Modules/Banking/Posting', 'app/Modules/Payables/Posting', 'app/Modules/Fees/Posting', 'app/Modules/Ledger/Posting']))
        ->toBe([])
        ->and(MutationScope::missingMoneyDirectories(['app/Modules/Fees/Calculation', 'app/Modules/Banking/Calculation', 'app/Modules/Payables/Calculation']))
        ->toBe(['App\Modules\Banking\Calculation']);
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
    $workflow = CiWorkflow::load();
    /** @var array{runs: array{steps: list<array{uses?: string, with?: array<string, string>}>}} $setup */
    $setup = Yaml::parseFile(base_path('../.github/actions/backend-setup/action.yml'));
    /** @var array{scripts: array<string, list<string>>} $composer */
    $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);

    expect($workflow->hasJob('mutation'))->toBeTrue();
    $job = $workflow->job('mutation');

    expect($job)->not->toHaveKey('if')
        ->and($job)->not->toHaveKey('continue-on-error')
        ->and($workflow->excusedSteps('mutation'))->toBe([])
        ->and(array_filter($workflow->stepsWith('mutation', 'uses', './.github/actions/backend-setup'), fn (array $step): bool => is_array($step['with'] ?? null) && ($step['with']['coverage'] ?? null) === 'pcov'))->toHaveCount(1)
        ->and($workflow->stepsWith('mutation', 'run', 'composer mutate'))->toHaveCount(1)
        ->and(array_filter($setup['runs']['steps'], fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'shivammathur/setup-php') && ($step['with']['coverage'] ?? null) === '${{ inputs.coverage }}'))->toHaveCount(1)
        ->and($composer['scripts']['mutate'])->toBe(['@test-db', '@php bin/mutate.php @additional_args']);
});

/**
 * What the mutation plugin hands each mutant's own test process, from the run's arguments: what its configuration
 * leaves (CliConfiguration::fromArguments), less the coverage options (MutationTest::start).
 *
 * @param  list<string>  $arguments
 * @return list<string>
 */
function mutantProcessArguments(array $arguments): array
{
    return array_values(array_filter((new CliConfiguration)->fromArguments($arguments), fn (string $argument): bool => ! str_starts_with($argument, '--coverage')));
}

/**
 * The exit code of a plain Pest process with $arguments, as a mutant's own, on a passing test file.
 *
 * @param  list<string>  $arguments
 */
function mutantProcessExit(array $arguments): int
{
    // Not a parallel worker's (this test may run in one): a mutant's process makes no worker database of its own.
    $result = Process::path(base_path())->timeout(120)->env(['PARATEST' => false, 'TEST_TOKEN' => false, 'UNIQUE_TEST_TOKEN' => false, 'LARAVEL_PARALLEL_TESTING' => false])
        ->run([PHP_BINARY, 'vendor/bin/pest', ...$arguments, 'tests/Modules/Fees/Calculation/MonthRangeTest.php']);

    return $result->exitCode() ?? -1;
}

it('hands each mutant\'s test process only options a plain run accepts, so a mutant can survive (C16 fix round 2, R-M1)', function (): void {
    // C6 to C16, `--passthru-php` (an option of parallel runs only) reached every mutant's own plain Pest process, which
    // refused it (exit 2) before running a test: every mutant was counted killed, and the gate could not fail.
    $arguments = mutantProcessArguments(MutationScope::pestArguments('/tmp/clover.xml'));
    expect(array_map(fn (string $argument): string => explode('=', $argument)[0], $arguments))->toBe(['--min']);

    // The canary: a mutant's process, with those options, runs a passing test file and passes; so a mutant no test
    // kills is reported alive. With the old option it dies before any test, as every mutant's did.
    expect(mutantProcessExit($arguments))->toBe(0)
        ->and(mutantProcessExit([...$arguments, ...mutantProcessArguments(["--passthru-php='-d' 'memory_limit=1G'"])]))->not->toBe(0);
});
