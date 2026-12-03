<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Fees\Actions\ApproveRefund;
use App\Modules\Fees\Actions\MarkRefundPaid;
use App\Modules\Fees\Actions\RequestRefund;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\RefundMethod;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;

/**
 * The refund tests' fixtures (RefundTest, the refund screens), on FeePayments::school(): Pema's March tuition of
 * Nu. 14,000 paid with Nu. 20,000 by mBoB on 12 March 2026, so Nu. 6,000 of it is held in advance; the accountant
 * signed in, and a principal to decide. Needs a test clock in November 2026.
 */
final class FeeRefunds
{
    /** @return array{school: School, accountant: User, principal: User, pema: Enrolment, section: Section, payment: FeePayment, line: FeePaymentLine} */
    public static function school(): array
    {
        ['school' => $school, 'accountant' => $accountant, 'pema' => $pema, 'section' => $section] = FeePayments::school();
        $principal = FeeConcessions::userWith($school, Role::Principal);
        ActsInSchool::signedIn($school, $accountant);
        $payment = FeePayments::record([[$pema->student_id, 20_000]]);

        return ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema, 'section' => $section, 'payment' => $payment, 'line' => $payment->lines()->sole()];
    }

    /** Asks, as the signed-in user, for $ngultrum of $line's advance back. */
    public static function request(FeePaymentLine $line, int $ngultrum = 6_000, string $reason = 'Paid twice by mistake', ?string $id = null): FeeRefund
    {
        return app(RequestRefund::class)->handle($line, Money::ngultrum($ngultrum), $reason, $id);
    }

    /** $refund approved by $principal (signed in for it), then $back signed in again. */
    public static function approve(School $school, FeeRefund $refund, User $principal, User $back): FeeRefund
    {
        return FeeConcessions::decideAs($school, $principal, $back, fn (): FeeRefund => app(ApproveRefund::class)->handle($refund));
    }

    /** Marks $refund paid as the signed-in user: by default by transfer from the bank today (15 November 2026), TR-5501. */
    public static function markPaid(FeeRefund $refund, RefundMethod $method = RefundMethod::BankTransfer, ?string $account = null, ?string $reference = 'TR-5501', string $on = '2026-11-15'): void
    {
        $account ??= FeePayments::account($method === RefundMethod::Cash ? '1010' : '1100');
        app(MarkRefundPaid::class)->handle($refund, $method, $account, $reference, CarbonImmutable::parse($on));
    }

    /** A refund of Nu. 6,000 requested, approved and paid (the defaults above). */
    public static function paid(School $school, FeePaymentLine $line, User $principal, User $back): FeeRefund
    {
        $refund = self::approve($school, self::request($line), $principal, $back);
        self::markPaid($refund);

        return $refund->refresh();
    }
}
