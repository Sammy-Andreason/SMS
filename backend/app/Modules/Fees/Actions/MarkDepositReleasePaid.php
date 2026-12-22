<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\HandlesDepositReleases;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Posting\DepositRefundPaid;
use App\Modules\Fees\RefundMethod;
use App\Modules\Fees\Support\DepositAccounts;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\PostingRefused;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\FormId;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Numbering\Numbering;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Marks the refund part of an approved release of a security deposit paid (pilot plan B2.5; spec 4.1, 4.2), as
 * MarkRefundPaid marks a fee refund paid: how it was paid ($method), from which money account, with the transfer's
 * journal number or the cheque's number (`reference`; none for cash, one typed is dropped), on which day ($paidOn).
 * It takes the next number of the one RF- sequence the fee refunds use (MarkRefundPaid::COUNTER and FORMAT, gapless per
 * financial year) into `refund_no`, sets `paid`, `paid_on` and `paid_at` (now: the same-day void rule reads it), and
 * posts P20 on $paidOn: only now does the refund leave Security deposits held. fees.deposit.record (the accountant's).
 * Auditable writes `fees.deposit_release.paid`.
 *
 * Refused: a release not approved (`release`, `fees.deposit.release.not_approved`), or one with no refund part, which
 * ends at approved (`release`, `fees.deposit.release.nothing_to_pay`); at a school that pays a deposit back only
 * against no dues, one whose student owes fees today (`release`, `fees.deposit.release.fees_owed_at_payment`, saying
 * how much); a day in the future (`paid_on`,
 * `fees.deposit.release.paid_on_future`), before the school day it was approved (`paid_on`,
 * `fees.deposit.release.paid_before_approval`), or in a closed month or none (`paid_on`,
 * `fees.deposit.release.period_closed`, asked of Periods::isOpen() first and said again when the month closes in
 * between); an account that is no money account (`paid_from_account_id`, `fees.deposit.release.account_invalid`) or
 * not of the method's kind (`…account_kind`: a transfer or a cheque from a bank account, cash from cash on hand); a
 * transfer or cheque with no reference (`reference`, `fees.deposit.release.reference_required`).
 *
 * The form's save is idempotent by the release's id (design 5.3, Platform\Database\FormId): a resent save finds the
 * release paid with exactly these details and does nothing; paid with others, it is `form`,
 * `fees.deposit.release.paid_changed`.
 *
 * The reference of money paid out takes no bank journal number lock and is not held unique (ruling R126): as a fee
 * refund's, it is the school's own outgoing transfer or cheque, which no receipt or deposit can share by mistake.
 *
 * Lock order (design 5.5): the student FOR KEY SHARE, their fee enrolments FOR UPDATE, the release FOR UPDATE
 * (Concerns\HandlesDepositReleases::lockRelease()), the balance lock of the account paid from when it is cash on
 * hand (MoneyAccounts::lockCash(), before the month, as every other writer of that balance), the month of $paidOn FOR
 * SHARE (Periods::lockOpen), then the RF- number before the journal's (counter order, as MarkRefundPaid).
 */
final readonly class MarkDepositReleasePaid
{
    use HandlesDepositReleases;

    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private DepositAccounts $accounts,
        private Periods $periods,
        private Numbering $numbering,
        private Poster $poster,
    ) {}

    public function handle(FeeDepositRelease $release, RefundMethod $method, string $paidFromAccountId, ?string $reference, CarbonImmutable $paidOn): void
    {
        $this->current->require();
        AccessContext::require(FeesPermission::DEPOSIT_RECORD);
        $paidOn = CalendarDay::of($paidOn);
        $reference = $method->needsReference() ? FieldInput::requiredText($reference, new FieldError('reference', 'fees.deposit.release.reference_required')) : null;

        Transactions::run(function () use ($release, $method, $paidFromAccountId, $reference, $paidOn): void {
            $locked = self::lockRelease($release);
            $same = fn (FeeDepositRelease $paid): bool => [$paid->method, $paid->paid_from_account_id, $paid->reference, $paid->paid_on?->toDateString()]
                === [$method, $paidFromAccountId, $reference, $paidOn->toDateString()];
            $resent = FormId::find(FeeDepositRelease::query()->where('status', DepositReleaseStatus::Paid), $locked->id, $same, new FieldError('form', 'fees.deposit.release.paid_changed'));
            if ($resent === null) {
                $this->pay($locked, $method, $paidFromAccountId, $reference, $paidOn);
            }
            self::syncFrom($release, $locked->refresh());
        });
    }

    private function pay(FeeDepositRelease $locked, RefundMethod $method, string $accountId, ?string $reference, CarbonImmutable $paidOn): void
    {
        if ($locked->status !== DepositReleaseStatus::Approved) {
            throw new FieldError('release', 'fees.deposit.release.not_approved');
        }
        if (! $locked->refund_amount->isPositive()) {
            throw new FieldError('release', 'fees.deposit.release.nothing_to_pay');
        }
        // The school's no-due rule a third time (accountant round 2 review, M2): fees may have come to be owed since
        // the approval. The release's own fees part was used at the approval, so nothing of it is left to count.
        $left = self::duesLeft($locked->refund_amount, Money::zero(), self::owedNow($locked->student_id, $this->clock->today()));
        if ($left !== null) {
            throw new FieldError('release', 'fees.deposit.release.fees_owed_at_payment', ['owed' => $left['owed']]);
        }
        if ($paidOn->greaterThan(CalendarDay::of($this->clock->today()))) {
            throw new FieldError('paid_on', 'fees.deposit.release.paid_on_future');
        }
        $approvedOn = $this->clock->local($locked->decided_at ?? throw new LogicException('An approved release has its decision time.'))->toDateString();
        if ($paidOn->toDateString() < $approvedOn) {
            throw new FieldError('paid_on', 'fees.deposit.release.paid_before_approval');
        }
        $this->accounts->assertTakes($accountId, $method->accountKind(),
            new FieldError('paid_from_account_id', 'fees.deposit.release.account_invalid'), new FieldError('paid_from_account_id', 'fees.deposit.release.account_kind'));
        // The cash guard: a refund in cash may not take cash on hand below nothing on any day from $paidOn on. Its
        // balance lock is taken before the month, the figure read after it.
        $fromCash = $this->accounts->lockCash($accountId);
        $year = $this->lockMonth($paidOn);
        if ($fromCash) {
            $available = $this->accounts->cashToGive($accountId, $paidOn);
            if ($locked->refund_amount->compare($available) > 0) {
                throw new FieldError('paid_from_account_id', 'fees.deposit.release.cash_overdrawn', ['available' => $available->format()]);
            }
        }
        $refundNo = $this->numbering->formatted(MarkRefundPaid::COUNTER, MarkRefundPaid::FORMAT, $year)->number;

        $locked->forceFill([
            'status' => DepositReleaseStatus::Paid,
            'method' => $method,
            'paid_from_account_id' => $accountId,
            'reference' => $reference,
            'refund_no' => $refundNo,
            'paid_on' => $paidOn->toDateString(),
            'paid_at' => now(),
        ])->save();
        $description = (string) __('fees.deposit.release.refund_journal', ['number' => $refundNo, 'reason' => $locked->reason]);
        $this->poster->post(DepositRefundPaid::request($locked->id, $locked->student_id, $accountId, $locked->refund_amount, $paidOn, $description));
    }

    /** $paidOn's month held open, its financial year's name returned; a closed month, or none, refused on `paid_on`. */
    private function lockMonth(CarbonImmutable $paidOn): string
    {
        if (! $this->periods->isOpen($paidOn)) {
            throw new FieldError('paid_on', 'fees.deposit.release.period_closed');
        }
        try {
            return $this->periods->lockOpen($paidOn);
        } catch (PostingRefused) {
            throw new PostingRefused('fees.deposit.release.period_closed', 'paid_on');
        }
    }
}
