<?php

declare(strict_types=1);

namespace Tests\Support\Money;

/**
 * One kind of step of the money property harness (design 10.2): it picks its arguments from the run (its random
 * generator and what has happened so far) and gives back a Step, a concrete call that can be applied again
 * unchanged ("replay the previous operation"). Every Action that calls the Poster is driven by an operation that
 * names it (action()); the PosterOperationsTest guard rail fails otherwise.
 */
interface Operation
{
    public function name(): string;

    /** The Action class this operation drives, or null for one that drives none (replay). */
    public function action(): ?string;

    /** How often it is picked, against the others' weights. */
    public function weight(): int;

    /** The next step of this kind, or null when there is none to take now (nothing to reverse yet, say). */
    public function next(MoneyProperty $run): ?Step;
}
