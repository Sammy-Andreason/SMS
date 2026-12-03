<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Platform\Money\Money;

/**
 * What one run of GenerateDues did for one enrolment: how many charges it issued, their gross total and what their
 * concessions took off; or that it issued
 * nothing because the day it would date them is in no open month of the books (`noOpenMonth`: nothing is written,
 * and the next run, once the month is open again or on a later day, makes them); or that it was refused
 * (`refused`, the message key: no fee calendar, a posting the books refused), from GenerateDues::attempt.
 */
final readonly class GenerateResult
{
    private function __construct(public int $charges, public Money $total, public bool $noOpenMonth, public ?string $refused, public Money $conceded) {}

    /** $total is the charges' gross; $conceded what the concessions written with them took off (C6). */
    public static function issued(int $charges, Money $total, ?Money $conceded = null): self
    {
        return new self($charges, $total, false, null, $conceded ?? Money::zero());
    }

    public static function nothing(): self
    {
        return new self(0, Money::zero(), false, null, Money::zero());
    }

    public static function noOpenMonth(): self
    {
        return new self(0, Money::zero(), true, null, Money::zero());
    }

    public static function refused(string $messageKey): self
    {
        return new self(0, Money::zero(), false, $messageKey, Money::zero());
    }
}
