<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * What an adjustment to a charge is (design 3.6): a `concession` written with the charge it reduces (C6, P3); a
 * `cancellation`, a credit note in effect (C10a, P4); a `write_off` of a debt (C10a, P5). Each reduces what is owed
 * on the charge while it is in force (not reversed); the charge keeps its gross amount.
 */
enum AdjustmentKind: string
{
    case Concession = 'concession';
    case Cancellation = 'cancellation';
    case WriteOff = 'write_off';

    /**
     * The kinds a request may ask for (fee_adjustment_requests, plan N3): a cancellation or a write-off. A concession is
     * written with its charge, never requested.
     *
     * @return list<self>
     */
    public static function requestable(): array
    {
        return [self::Cancellation, self::WriteOff];
    }

    /** Who decides an adjustment of this kind (design 6.3): a cancellation's, a write-off's or a concession's approver. */
    public function approvePermission(): string
    {
        return match ($this) {
            self::Concession => FeesPermission::CONCESSION_APPROVE,
            self::Cancellation => FeesPermission::CANCELLATION_APPROVE,
            self::WriteOff => FeesPermission::WRITEOFF_APPROVE,
        };
    }
}
