<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * Where a release of a student's security deposit stands (pilot plan B2.4b; spec 4.1): `requested` (asked by the
 * accountant, waiting for the principal), then `approved` or `rejected` (never by its maker, D34); an approved release
 * with a refund part is `paid` once the money has gone back to the family (B2.5, P20); and `void` (B2.5). Rejected and
 * void are final. From approval on nothing changes but the marking paid and the void (the freeze trigger); a paid
 * release may still be voided (B2.5, R37).
 */
enum DepositReleaseStatus: string
{
    case Requested = 'requested';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Paid = 'paid';
    case Void = 'void';

    /**
     * The releases that hold their parts of the student's deposit (not rejected or void): what a new release may not
     * take (Queries\DepositsHeld::available(), the trigger `fee_deposits_held`).
     *
     * @return list<self>
     */
    public static function holding(): array
    {
        return [self::Requested, self::Approved, self::Paid];
    }

    /**
     * holding()'s values, as the SQL binds or lists them.
     *
     * @return list<string>
     */
    public static function holdingValues(): array
    {
        return array_column(self::holding(), 'value');
    }

    /**
     * The releases whose damages and fees parts the books have posted (P21 and P22 post on approval): what the books'
     * Security deposits held is less of (Queries\DepositsHeld::perStudent()), with the refund part of a paid one (P20).
     *
     * @return list<self>
     */
    public static function posted(): array
    {
        return [self::Approved, self::Paid];
    }

    /** @return list<string> posted()'s values, for a query. */
    public static function postedValues(): array
    {
        return array_column(self::posted(), 'value');
    }
}
