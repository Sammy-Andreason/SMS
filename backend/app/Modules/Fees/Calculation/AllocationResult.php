<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Platform\Money\Money;

/**
 * What the Allocator made of one student's money (design 3.8): the allocations, each to one charge and never of
 * nothing, in the order they settle; and the rest, held as advance for the student (D16).
 */
final readonly class AllocationResult
{
    /** @var list<array{chargeId: string, amount: Money}> */
    public array $allocations;

    public Money $advance;

    /**
     * @param  list<array{chargeId: string, amount: Money}>  $allocations
     */
    public function __construct(array $allocations, Money $advance)
    {
        $this->allocations = $allocations;
        $this->advance = $advance;
    }

    /** What the allocations settle together: the money less its advance. */
    public function allocated(): Money
    {
        return Money::sum(array_column($this->allocations, 'amount'));
    }
}
