<?php

declare(strict_types=1);

namespace App\Platform\Money;

/**
 * How a calculated amount is rounded (Money::percentage, Money::roundTo). Fees use HalfUpNgultrum (D2, the
 * `fees.rounding` setting). Half-up rounds an exact half away from zero; down rounds toward zero.
 */
enum RoundingMode: string
{
    case HalfUpNgultrum = 'half_up_ngultrum';
    case DownNgultrum = 'down_ngultrum';
    case HalfUpChhetrum = 'half_up_chhetrum';

    /** The unit the result is a whole number of, in chhetrum. */
    public function unit(): int
    {
        return $this === self::HalfUpChhetrum ? 1 : Money::CHHETRUM_PER_NGULTRUM;
    }

    public function halfUp(): bool
    {
        return $this !== self::DownNgultrum;
    }
}
