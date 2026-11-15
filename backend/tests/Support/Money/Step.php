<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use Closure;

/**
 * A step of a money property run, with its arguments fixed: $apply calls the real Action, then records what it did
 * in the run's own model (keyed, so applying it again records nothing new). A FieldError from it is a refusal, a
 * valid outcome; anything else is a failure. A replay ($isReplay) must leave the books exactly as they were.
 */
final readonly class Step
{
    /** @param  Closure(): void  $apply */
    public function __construct(
        public string $description,
        public Closure $apply,
        public bool $isReplay = false,
    ) {}
}
