<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * Where a refund of advance stands (design 3.6, 6.3; D25; plan N4): `submitted` (waiting for the principal), then
 * `approved` or `rejected` (never by its maker, D34); an approved refund is `paid` once the money has gone (P10, its
 * voucher number); and `void`, from any of submitted, approved or paid (a paid one's journal reversed). Rejected and
 * void are final; a paid refund changes only by its void (the freeze trigger).
 */
enum RefundStatus: string
{
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Paid = 'paid';
    case Void = 'void';

    /**
     * The refunds that hold their part of the payment line (design 3.6: not rejected or void): what of the line no
     * charge and no other refund may use (Queries\Outstanding, Schema\SettlementTriggers).
     *
     * @return list<self>
     */
    public static function holding(): array
    {
        return [self::Submitted, self::Approved, self::Paid];
    }

    /**
     * holding()'s values, as the SQL binds or lists them (Queries\Outstanding, Schema\SettlementTriggers,
     * VoidPayment).
     *
     * @return list<string>
     */
    public static function holdingValues(): array
    {
        return array_column(self::holding(), 'value');
    }

    /**
     * The refunds the books have paid out (P10 posts when a refund is paid): what the books' advance is less of
     * (Queries\Outstanding::advancePerStudent(), as ledger:verify reads it).
     *
     * @return list<self>
     */
    public static function booked(): array
    {
        return [self::Paid];
    }
}
