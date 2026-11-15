<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use Closure;

/**
 * One kind of step of the money property harness (design 10.2): $next picks its arguments from the run (its random
 * generator and what has happened so far) and gives back a Step, a concrete call that can be applied again unchanged
 * ("replay the previous operation"), or null when there is none to take now. Every Action that calls the Poster is
 * driven by an operation that names it ($action); the PosterOperationsTest guard rail fails otherwise.
 */
final readonly class Operation
{
    /**
     * @param  string|null  $action  the Action class it drives, or null for one that drives none (replay)
     * @param  int  $weight  how often it is picked, against the others' weights
     * @param  Closure(MoneyProperty): ?Step  $next
     */
    public function __construct(
        public string $name,
        public ?string $action,
        public int $weight,
        public Closure $next,
    ) {}
}
