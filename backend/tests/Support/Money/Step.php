<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use Closure;

/**
 * A step of a money property run, with its arguments fixed: $apply calls the real Action, then records what it did
 * in the run's own model (keyed, so applying it again records nothing new). A FieldError named in $refusals is a
 * valid outcome; any other refusal, and any other error, is a failure. A replay ($isReplay) must leave the books exactly as they were.
 */
final readonly class Step
{
    /**
     * @param  Closure(): void  $apply
     * @param  list<string>  $refusals  the refusals ("field|message key") that are valid outcomes of this step; any
     *                                  other fails the run
     */
    public function __construct(
        public string $operation,
        public string $description,
        public Closure $apply,
        public array $refusals,
        public bool $isReplay = false,
    ) {}
}
