<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\HandlesRefunds;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Posting\RefundPaid;
use App\Modules\Fees\RefundMethod;
use App\Modules\Fees\RefundStatus;
use App\Modules\Fees\Support\DepositAccounts;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\PostingRefused;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\FormId;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Numbering\Numbering;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Marks an approved refund paid (design 3.6, 4.4 P10, 7.1; D25, D28): how it was paid ($method), from which money
 * account, with the transfer's journal number or the cheque's number (`reference`; none for cash, one typed is
 * dropped), on which day ($paidOn, the bank's or the cash book's). It takes its voucher number (`fees.refund.format`,
 * `RF-{FY}-{000000}`, gapless per financial year) and posts P10 on that day: only now does the advance leave the
 * books. fees.refund.request (the accountant's). Auditable writes `fees.refund.paid`.
 *
 * Refused: a refund not approved (`refund`, `fees.refund.not_approved`); a day in the future (`paid_on`,
 * `fees.refund.paid_on_future`), before the payment it refunds was in the books (`paid_on`,
 * `fees.refund.paid_before_payment`), before the school day it was approved (`paid_on`,
 * `fees.refund.paid_before_approval`, review M2), or in a closed month or none (`paid_on`, `fees.refund.period_closed`: asked of
 * Periods::isOpen() first, and lockOpen()'s own refusal said the same when the month closes in between); an account
 * that is no money account (`paid_from_account_id`, `fees.refund.account_invalid`: Support\DepositAccounts::
 * assertTakes(), RecordPayment's own check, asks it first, since a refused account would reach the lines trigger as
 * a raw QueryException) or not of the method's kind (`…account_kind`: a transfer or a cheque from a bank account, cash from
 * cash on hand, never petty cash; the C7a ruling, mirrored); a transfer or cheque with no reference (`reference`,
 * `fees.refund.reference_required`).
 *
 * The form's save is idempotent by the refund's id (design 5.3, Platform\Database\FormId): a resent save finds the
 * refund paid with exactly these details and does nothing; paid with others, it is `form`, `fees.refund.paid_changed`.
 *
 * Lock order (design 5.5): the student FOR KEY SHARE, their fee enrolments FOR UPDATE, the refund and its line's
 * payment FOR UPDATE (Concerns\HandlesRefunds::lockRefund()), the balance lock of the account paid from when it is
 * cash on hand (MoneyAccounts::lockCash(), before the month, as every other writer of that balance), the month of
 * $paidOn FOR SHARE (Periods::lockOpen), then the voucher number before the journal's (counter order).
 */
final readonly class MarkRefundPaid
{
    use HandlesRefunds;

    /** The refund vouchers' counter (Numbering), per financial year. */
    public const string COUNTER = 'refund';

    /** The refund voucher number format setting (D28). */
    public const string FORMAT = 'fees.refund.format';

    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private DepositAccounts $accounts,
        private Periods $periods,
        private Numbering $numbering,
        private Poster $poster,
    ) {}

    public function handle(FeeRefund $refund, RefundMethod $method, string $paidFromAccountId, ?string $reference, CarbonImmutable $paidOn): void
    {
        $this->current->require();
        AccessContext::require(FeesPermission::REFUND_REQUEST);
        $paidOn = CalendarDay::of($paidOn);
        $reference = $method->needsReference() ? FieldInput::requiredText($reference, new FieldError('reference', 'fees.refund.reference_required')) : null;

        Transactions::run(function () use ($refund, $method, $paidFromAccountId, $reference, $paidOn): void {
            $locked = self::lockRefund($refund);
            $same = fn (FeeRefund $paid): bool => [$paid->method, $paid->paid_from_account_id, $paid->reference, $paid->paid_on?->toDateString()]
                === [$method, $paidFromAccountId, $reference, $paidOn->toDateString()];
            $resent = FormId::find(FeeRefund::query()->where('status', RefundStatus::Paid), $locked->id, $same, new FieldError('form', 'fees.refund.paid_changed'));
            if ($resent === null) {
                $this->pay($locked, $method, $paidFromAccountId, $reference, $paidOn);
            }
            self::syncFrom($refund, $locked);
        });
    }

    private function pay(FeeRefund $locked, RefundMethod $method, string $accountId, ?string $reference, CarbonImmutable $paidOn): void
    {
        if ($locked->status !== RefundStatus::Approved) {
            throw new FieldError('refund', 'fees.refund.not_approved');
        }
        if ($paidOn->greaterThan(CalendarDay::of($this->clock->today()))) {
            throw new FieldError('paid_on', 'fees.refund.paid_on_future');
        }
        $payment = FeePayment::query()->findOrFail($locked->line->fee_payment_id);
        if ($paidOn->lessThan($payment->entry_date)) {
            throw new FieldError('paid_on', 'fees.refund.paid_before_payment');
        }
        // Money is not paid back before the principal approved it (review M2): the advance it pays may have arisen
        // only lately (a cancellation's release), so an earlier day could leave the advance negative in between.
        $approvedOn = $this->clock->local($locked->decided_at ?? throw new LogicException('An approved refund has its decision time.'))->toDateString();
        if ($paidOn->toDateString() < $approvedOn) {
            throw new FieldError('paid_on', 'fees.refund.paid_before_approval');
        }
        $this->accounts->assertTakes($accountId, $method->accountKind(),
            new FieldError('paid_from_account_id', 'fees.refund.account_invalid'), new FieldError('paid_from_account_id', 'fees.refund.account_kind'));
        // The cash guard: a refund in cash may not take cash on hand below nothing on any day from $paidOn on. Its
        // balance lock is taken before the month, the figure read after it.
        $fromCash = $this->accounts->lockCash($accountId);
        $year = $this->lockMonth($paidOn);
        if ($fromCash) {
            $available = $this->accounts->cashToGive($accountId, $paidOn);
            if ($locked->amount->compare($available) > 0) {
                throw new FieldError('paid_from_account_id', 'fees.refund.cash_overdrawn', ['available' => $available->format()]);
            }
        }
        $voucherNo = $this->numbering->formatted(self::COUNTER, self::FORMAT, $year)->number;

        $locked->forceFill([
            'status' => RefundStatus::Paid,
            'method' => $method,
            'paid_from_account_id' => $accountId,
            'reference' => $reference,
            'voucher_no' => $voucherNo,
            'paid_on' => $paidOn->toDateString(),
        ])->save();
        $description = (string) __('fees.refund.journal', ['voucher' => $voucherNo, 'reason' => $locked->reason]);
        $this->poster->post(RefundPaid::request($locked->id, $locked->student_id, $locked->amount, $paidOn, $accountId, $description));
    }

    /** $paidOn's month held open (step 7), its financial year's name returned; a closed month, or none, refused on `paid_on`. */
    private function lockMonth(CarbonImmutable $paidOn): string
    {
        if (! $this->periods->isOpen($paidOn)) {
            throw new FieldError('paid_on', 'fees.refund.period_closed');
        }
        try {
            return $this->periods->lockOpen($paidOn);
        } catch (PostingRefused) {
            throw new PostingRefused('fees.refund.period_closed', 'paid_on');
        }
    }
}
