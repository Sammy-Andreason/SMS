<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Platform\Money\Money;

/**
 * What one run of GenerateDues did for one enrolment: how many charges it issued and their total, or that it issued
 * nothing because a charge's day is in no open month of the books (`noOpenMonth`: every month closed, or a month
 * closed after an open one; design 3.7, the C5a carries). Then nothing is written for the enrolment, and the job and
 * the screen count it rather than stop.
 */
final readonly class GenerateResult
{
    private function __construct(public int $charges, public Money $total, public bool $noOpenMonth) {}

    public static function issued(int $charges, Money $total): self
    {
        return new self($charges, $total, false);
    }

    public static function nothing(): self
    {
        return new self(0, Money::zero(), false);
    }

    public static function noOpenMonth(): self
    {
        return new self(0, Money::zero(), true);
    }
}
