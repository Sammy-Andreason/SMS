<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;
use Tests\Support\MutationScope;

/**
 * The commands of `composer mutate`.
 *
 * @return list<string>
 */
function mutateScript(): array
{
    /** @var array{scripts: array<string, list<string>|string>} $composer */
    $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);

    return (array) ($composer['scripts']['mutate'] ?? []);
}

/**
 * The steps of the CI workflow's `mutation` job.
 *
 * @return list<array{uses?: string, run?: string, with?: array<string, string>}>
 */
function mutationJobSteps(): array
{
    /** @var array{jobs: array<string, array{steps: list<array{uses?: string, run?: string, with?: array<string, string>}>}>} $workflow */
    $workflow = Yaml::parseFile(base_path('../.github/workflows/ci.yml'));

    expect($workflow['jobs'])->toHaveKey('mutation');

    return $workflow['jobs']['mutation']['steps'];
}

it('mutates every namespace in the declared scope', function (): void {
    // composer mutate migrates the test database, then runs bin/mutate.php, which hands Pest the scope's arguments.
    expect(mutateScript())->toContain('@php bin/mutate.php @additional_args')
        ->and((string) file_get_contents(base_path('bin/mutate.php')))->toContain('...MutationScope::pestArguments(),');

    $arguments = MutationScope::pestArguments();
    $paths = [];
    foreach ($arguments as $argument) {
        if (str_starts_with($argument, '--path=')) {
            $paths = [...$paths, ...explode(',', substr($argument, strlen('--path=')))];
        }
    }
    $declared = array_map(MutationScope::path(...), MutationScope::NAMESPACES);
    sort($paths);
    sort($declared);

    // Exactly the declared scope, and one surviving mutant fails the run.
    expect($paths)->toBe($declared)
        ->and($arguments)->toContain('--mutate', '--parallel', '--min=100', '--covered-only')
        ->and(array_filter($arguments, fn (string $argument): bool => str_starts_with($argument, '--class=')))->toBeEmpty();

    // Each declared namespace is real code: a directory holding classes of that namespace.
    foreach (MutationScope::NAMESPACES as $namespace) {
        $files = glob(base_path(MutationScope::path($namespace)).'/*.php') ?: [];
        $inNamespace = array_filter($files, fn (string $file): bool => str_contains((string) file_get_contents($file), "namespace {$namespace};"));

        expect($inNamespace)->not->toBeEmpty($namespace);
    }

    // The CI job runs that command with a coverage driver, which mutation testing needs.
    $steps = mutationJobSteps();
    $php = array_values(array_filter($steps, fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'shivammathur/setup-php')));
    $runs = array_map(fn (array $step): string => $step['run'] ?? '', $steps);

    expect($php)->toHaveCount(1)
        ->and($php[0]['with']['coverage'] ?? null)->toBe('pcov')
        ->and(array_filter($runs, fn (string $run): bool => trim($run) === 'composer mutate'))->toHaveCount(1);
});
