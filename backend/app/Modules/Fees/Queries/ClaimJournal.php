<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\PaymentMethod;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * The parent side's journal number rule (F4; P13, P14): a number is taken school-wide, in any account, by a standing
 * mBoB, MPay or bank-transfer payment (a confirmed claim through its payment) or by a waiting claim. A cheque, cash, a
 * voided payment and a rejected claim hold nothing. The clerk's own rule (per receiving account, DuplicateReference)
 * is unchanged: this one is stricter, since a parent cannot say which account the money went into.
 */
final class ClaimJournal
{
    /** The methods whose journal number a claim may not repeat. */
    private const array METHODS = [PaymentMethod::Mbob, PaymentMethod::Mpay, PaymentMethod::BankTransfer];

    /**
     * The day $key was first used, in the current school: the earliest of a standing payment's bank date and a waiting
     * claim's sent day (the school's calendar day). Null when it is free. The date is all a parent is told.
     */
    public static function firstUse(string $key): ?CarbonImmutable
    {
        $paid = FeePayment::query()
            ->whereNull('voided_at')
            ->where('bank_ref_key', $key)
            ->whereIn('method', self::METHODS)
            ->min('received_on');

        $sent = FeePaymentClaim::query()
            ->where('status', ClaimStatus::Waiting)
            ->where('journal_key', $key)
            ->min('sent_at');

        $days = [];
        if (is_string($paid)) {
            $days[] = CarbonImmutable::parse($paid)->startOfDay();
        }
        if (is_string($sent)) {
            $local = app(SchoolClock::class)->local(CarbonImmutable::parse($sent));
            $days[] = CarbonImmutable::parse($local->toDateString())->startOfDay();
        }

        return $days === [] ? null : min($days);
    }
}
