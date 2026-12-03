<?php

declare(strict_types=1);

namespace Tests\Support;

use LogicException;
use Symfony\Component\Yaml\Yaml;

/**
 * The CI workflow (`.github/workflows/ci.yml`) as the guard rails read it: its triggers, a job, and a job's steps
 * that use an action or run a command. Read-only.
 */
final readonly class CiWorkflow
{
    /** @param  array{on: array<string, mixed>, jobs: array<string, array<string, mixed>>}  $workflow */
    private function __construct(private array $workflow) {}

    public static function load(): self
    {
        /** @var array{on: array<string, mixed>, jobs: array<string, array<string, mixed>>} $workflow */
        $workflow = Yaml::parseFile(base_path('../.github/workflows/ci.yml'));

        return new self($workflow);
    }

    /** @return array<string, mixed> */
    public function triggers(): array
    {
        return $this->workflow['on'];
    }

    /** @return array<string, mixed> */
    public function job(string $name): array
    {
        return $this->workflow['jobs'][$name] ?? throw new LogicException("The workflow has no job [{$name}].");
    }

    public function hasJob(string $name): bool
    {
        return array_key_exists($name, $this->workflow['jobs']);
    }

    /**
     * The steps of $job.
     *
     * @return list<array<string, mixed>>
     */
    public function steps(string $job): array
    {
        /** @var list<array<string, mixed>> $steps */
        $steps = $this->job($job)['steps'] ?? [];

        return $steps;
    }

    /**
     * The steps of $job whose $key (`run`, `uses`) is $value.
     *
     * @return list<array<string, mixed>>
     */
    public function stepsWith(string $job, string $key, string $value): array
    {
        return array_values(array_filter($this->steps($job), fn (array $step): bool => ($step[$key] ?? null) === $value));
    }

    /**
     * The steps of $job that are conditional or excused (`if`, `continue-on-error`).
     *
     * @return list<array<string, mixed>>
     */
    public function excusedSteps(string $job): array
    {
        return array_values(array_filter($this->steps($job), fn (array $step): bool => array_key_exists('if', $step) || array_key_exists('continue-on-error', $step)));
    }
}
