<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * A charge's status word on the screens (design 3.6, "Status words"; C12), worked out by Calculation\ChargeStatus and
 * never stored: not yet due, due (from the due day to the due day plus the grace days, D4), overdue (past them, still
 * owed), part paid (owed, some of it paid, not yet overdue), paid (nothing owed, however settled but by a cancellation
 * or a write-off alone), cancelled, written off.
 */
enum ChargeState: string
{
    case NotYetDue = 'not_yet_due';
    case Due = 'due';
    case Overdue = 'overdue';
    case PartPaid = 'part_paid';
    case Paid = 'paid';
    case Cancelled = 'cancelled';
    case WrittenOff = 'written_off';

    public function label(): string
    {
        return (string) __('fees.status.word.'.$this->value);
    }

    /** Whether something is still owed on a charge of this status. */
    public function owing(): bool
    {
        return in_array($this, [self::NotYetDue, self::Due, self::Overdue, self::PartPaid], true);
    }

    /** The kit's pill tone for the word. */
    public function tone(): string
    {
        return match ($this) {
            self::Overdue => 'bad',
            self::Due, self::PartPaid => 'warn',
            self::Paid => 'good',
            self::NotYetDue, self::Cancelled, self::WrittenOff => 'mute',
        };
    }
}
