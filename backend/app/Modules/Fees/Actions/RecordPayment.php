<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Input\CheckedPayment;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordPaymentInput;
use App\Modules\Fees\Calculation\AllocationResult;
use App\Modules\Fees\Calculation\Allocator;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\DuplicateBankReference;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Queries\DuplicateReference;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\PostingRefused;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\ConstraintMode;
use App\Platform\Database\FormId;
use App\Platform\Database\Transactions;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Numbering\Numbering;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;

/**
 * Records a payment (design 3.6, 3.8, 5.2 to 5.5; D14 to D19, D28): one amount by one method into one money account
 * of the method's kind, split by student (D17), each student's part settling their open charges oldest first (D15)
 * or as the clerk split it, the rest held as advance (D16), with a gapless receipt number and its journal (P6), in
 * one transaction. Needs fees.payment.record (the accountant's; support and facilitators never, Review Focus 9). The
 * input is checked first on its own (Input\CheckedPayment).
 *
 * Lock order (design 5.5; Queries\FeeEnrolmentLocks): the students FOR KEY SHARE, in id order; for a student with no
 * fee enrolment, the newest enrolment not void FOR SHARE and its fee enrolment made (EnsureFeeEnrolment: a payment
 * freezes the fees start month, ruled so, since money received must be recordable), in student id order; every fee
 * enrolment of the students FOR UPDATE, in id order. A double submit is serialised there and finds the first
 * payment (design 5.3). Then the month locked open, then the receipt number, before the journal's (Counter order).
 * The new payment's own row is locked by the allocations' line check (its own, seen by nobody else).
 *
 * The duplicate index is the real check of a reference: one saved at the same moment by another clerk makes the
 * insert fail, answered after the rollback as DuplicateBankReference with that receipt. That answer needs the
 * savepoint, so this is never run under Transactions::flat. The form id's idempotency is Platform\Database\FormId. The entry date is the bank's date, or today's for a
 * closed month when the clerk asks (lockEntryMonth(), D19).
 */
final readonly class RecordPayment
{
    public const string AUDIT = 'fees.payment.recorded';

    /** The receipts' counter (Numbering), per financial year. */
    public const string RECEIPT_COUNTER = 'receipt';

    /** The receipt number format setting (D28). */
    public const string RECEIPT_FORMAT = 'fees.receipt.format';

    /** A bank date in a closed month, without "post on today's date instead" (D19). */
    public const string PERIOD_CLOSED = 'fees.payment.period_closed';

    /** A date in no month of the books yet: its financial year is not made (C8, C7b review M4). */
    public const string PERIOD_MISSING = 'fees.payment.period_missing';

    /** The index that keeps a bank journal number to one standing payment per receiving account. */
    public const string REFERENCE_INDEX = 'fee_payments_bank_ref_once';

    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private EnsureFeeEnrolment $ensure,
        private BooksSetup $books,
        private MoneyAccounts $moneyAccounts,
        private Periods $periods,
        private Numbering $numbering,
        private Poster $poster,
        private AuditWriter $audit,
    ) {}

    public function handle(RecordPaymentInput $in): FeePayment
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::PAYMENT_RECORD)->userId;
        $payment = CheckedPayment::of($in);

        try {
            return Transactions::run(fn (): FeePayment => $this->record($payment, $userId));
        } catch (QueryException $e) {
            // Rolled back: what the other clerk committed can be read now.
            if (Violation::is($e, self::REFERENCE_INDEX) && $payment->bankRefKey !== null) {
                $first = DuplicateReference::standing($payment->depositAccountId, $payment->bankRefKey);
                // Voided meanwhile: the number is free again, so the clerk saves once more.
                throw $first === null ? new FieldError('bank_ref', 'fees.payment.reference_freed') : DuplicateBankReference::of($first);
            }

            // The id taken meanwhile: the same payload is that payment; another, or another school's id, is refused.
            return FormId::answer($e, FeePayment::query(), $payment->id, self::sameAs($payment), new FieldError('form', 'fees.payment.changed'), new FieldError('form', 'fees.payment.id_invalid')) ?? throw $e;
        }
    }

    private function record(CheckedPayment $payment, string $userId): FeePayment
    {
        $studentIds = $payment->studentIds();
        if (FeeEnrolmentLocks::students($studentIds) !== $studentIds) {
            throw new FieldError('lines', 'fees.payment.student_unknown');
        }
        $this->ensureFeeEnrolments($payment);
        FeeEnrolmentLocks::feeEnrolmentsOf($studentIds);

        $existing = self::same($payment);
        if ($existing !== null) {
            return $existing;
        }

        $this->checkFacts($payment);

        $allocations = [];
        $open = Outstanding::openCharges($studentIds);
        foreach ($payment->lines as $line) {
            $allocations[$line->studentId] = Allocator::allocate($line->amount, $open[$line->studentId] ?? [], $line->manualSplit, $payment->field($line->studentId, 'allocation'));
        }

        [$entryDate, $year] = $this->lockEntryMonth($payment);
        $receiptNo = $this->numbering->formatted(self::RECEIPT_COUNTER, self::RECEIPT_FORMAT, $year)->number;

        $record = new FeePayment([
            'receipt_no' => $receiptNo,
            'received_on' => $payment->receivedOn->toDateString(),
            'entry_date' => $entryDate->toDateString(),
            'method' => $payment->method,
            'deposit_account_id' => $payment->depositAccountId,
            'bank_ref' => $payment->bankRef,
            'bank_ref_key' => $payment->bankRefKey,
            'amount' => $payment->amount(),
            'payer_name' => $payment->payerName,
            'note' => $payment->note,
            'recorded_by_user_id' => $userId,
            'recorded_at' => now(),
            'payload_hash' => $payment->hash(),
        ]);
        $record->id = $payment->id;
        $record->save();

        foreach ($payment->lines as $line) {
            $this->writeLine($record, $line, $allocations[$line->studentId], $userId);
        }
        ConstraintMode::check('fee_payment_lines_sum');

        $this->poster->post(PaymentRecorded::request($record->id, $payment->depositAccountId, $record->amount, $entryDate, (string) __('fees.payment.journal', ['receipt' => $receiptNo]), $allocations));
        $this->audit->record(self::AUDIT, $record, after: [
            'receipt_no' => $receiptNo, 'amount' => $record->amount->chhetrum, 'method' => $payment->method->value, 'received_on' => $payment->receivedOn->toDateString(), 'entry_date' => $entryDate->toDateString(),
            'students' => count($payment->lines), 'advance' => Money::sum(array_map(fn (AllocationResult $result): Money => $result->advance, $allocations))->chhetrum,
        ]);

        return $record;
    }

    /**
     * The fact date not after the school's today nor before the switch-over date (D19; the Poster refuses the entry
     * date too); the deposit account a live money account (asked first, so an archived or non-postable one never
     * reaches the lines trigger) of the method's kind; the reference on no standing payment into the same account,
     * unless either is a cheque (R6).
     */
    private function checkFacts(CheckedPayment $payment): void
    {
        $day = $payment->receivedOn->toDateString();
        if ($day > $this->clock->today()->toDateString()) {
            throw new FieldError('received_on', 'fees.payment.date_in_future');
        }
        $switchOver = $this->books->switchOverDate() ?? throw new FieldError('form', 'ledger.books.not_set_up');
        if ($day < $switchOver->toDateString()) {
            throw new FieldError('received_on', 'fees.payment.before_switch_over');
        }
        if (! $this->moneyAccounts->isMoneyAccount($payment->depositAccountId)) {
            throw new FieldError('deposit_account_id', 'fees.payment.deposit_account_invalid');
        }
        if (! $this->moneyAccounts->isMoneyAccount($payment->depositAccountId, $payment->method->depositKind())) {
            throw new FieldError('deposit_account_id', 'fees.payment.deposit_account_kind');
        }
        if ($payment->bankRefKey !== null && $payment->method !== PaymentMethod::Cheque) {
            $first = DuplicateReference::standing($payment->depositAccountId, $payment->bankRefKey);
            if ($first !== null) {
                throw DuplicateBankReference::of($first);
            }
        }
    }

    /**
     * The day the books see the money (design 5.4, D19), its month locked open (step 7), and that month's financial
     * year: the bank's date when its month is open; when it is not, today's, if the clerk asked to post on today's date
     * instead (`postOnToday`, the bank's date kept on the receipt and for matching), else refused on the bank's date
     * (`received_on`, `fees.payment.period_closed`). With today's month closed too, lockOpen's own refusal stands
     * (`entry_date`, `ledger.period_closed`): only reopening a month helps then. A date in no month of the books (its
     * financial year not made yet, say 1 January before the new year exists) is no closed month: it is refused as
     * `fees.payment.period_missing`, on `received_on` for the bank's date and on `entry_date` for today's (the ledger
     * marks that refusal `noMonth`), and today's date is not offered for it. A refused lock still holds the closed month's row FOR SHARE until the transaction
     * ends (PeriodLock reads the month FOR SHARE, then checks it is open); the transaction carries on.
     *
     * @return array{CarbonImmutable, string}
     */
    private function lockEntryMonth(CheckedPayment $payment): array
    {
        try {
            return [$payment->receivedOn, $this->periods->lockOpen($payment->receivedOn)];
        } catch (PostingRefused $refused) {
            if ($refused->noMonth) {
                throw new PostingRefused(self::PERIOD_MISSING, 'received_on');
            }
            if (! $payment->postOnToday) {
                throw new PostingRefused(self::PERIOD_CLOSED, 'received_on');
            }
            $today = CalendarDay::of($this->clock->today());

            try {
                return [$today, $this->periods->lockOpen($today)];
            } catch (PostingRefused $closed) {
                throw $closed->noMonth ? new PostingRefused(self::PERIOD_MISSING, 'entry_date') : $closed;
            }
        }
    }

    /** One student's line and its allocations at receipt, dated the entry date (the day the books see the money). */
    private function writeLine(FeePayment $payment, PaymentLineInput $line, AllocationResult $result, string $userId): void
    {
        $written = FeePaymentLine::query()->create(['fee_payment_id' => $payment->id, 'student_id' => $line->studentId, 'amount' => $line->amount]);
        foreach ($result->allocations as $allocation) {
            FeeAllocation::query()->create([
                'fee_payment_line_id' => $written->id,
                'fee_charge_id' => $allocation['chargeId'],
                'amount' => $allocation['amount'],
                'allocated_on' => $payment->entry_date->toDateString(),
                'at_receipt' => true,
                'by_user_id' => $userId,
            ]);
        }
    }

    /**
     * Every student of the payment with no fee enrolment gets one (plan Phase C: the locks and the triggers need the
     * row), on their newest enrolment not void, in student id order: each such enrolment read FOR SHARE first, then
     * the fee enrolments made. Refused on the student's line when they have no such enrolment (or it was voided while
     * this waited for its lock), when its year has no fee calendar yet (the office makes it first), or before fees are
     * started.
     */
    private function ensureFeeEnrolments(CheckedPayment $payment): void
    {
        $billed = Enrolment::query()->whereIn('student_id', $payment->studentIds())->whereIn('id', FeeEnrolment::query()->select('enrolment_id'))->get(['student_id'])->map(fn (Enrolment $enrolment): string => $enrolment->student_id)->all();

        $enrolments = [];
        foreach (array_diff($payment->studentIds(), $billed) as $studentId) {
            $newest = Enrolment::query()->where('enrolments.student_id', $studentId)->where('enrolments.status', '<>', EnrolmentStatus::Void->value)
                ->join('academic_years', 'academic_years.id', '=', 'enrolments.academic_year_id')
                ->orderByDesc('academic_years.starts_on')->value('enrolments.id');
            $enrolments[$studentId] = Enrolment::query()->whereKey($newest ?? throw new FieldError($payment->field($studentId, 'student_id'), 'fees.payment.student_not_enrolled'))
                ->sharedLock()->firstOrFail();
        }

        foreach ($enrolments as $studentId => $enrolment) {
            try {
                $this->ensure->handle($enrolment);
            } catch (FieldError $refused) {
                throw match ($refused->messageKey) {
                    'fees.calendar.missing' => new FieldError($payment->field($studentId, 'student_id'), 'fees.payment.no_fee_calendar'),
                    'fees.start.not_started' => new FieldError($payment->field($studentId, 'student_id'), 'fees.payment.fees_not_started'),
                    // Voided while this waited for its share lock: no enrolment to take fees for now.
                    'fees.enrolment.void' => new FieldError($payment->field($studentId, 'student_id'), 'fees.payment.student_not_enrolled'),
                    default => $refused,
                };
            }
        }
    }

    /**
     * The payment already recorded under the id when its payload hash matches (a double submit); one under the id
     * with another payload is refused (`form`, `fees.payment.changed`); null when there is none (FormId).
     */
    private static function same(CheckedPayment $payment): ?FeePayment
    {
        return FormId::find(FeePayment::query(), $payment->id, self::sameAs($payment), new FieldError('form', 'fees.payment.changed'));
    }

    /** @return Closure(FeePayment): bool whether a payment saved under the id is $payment's submission */
    private static function sameAs(CheckedPayment $payment): Closure
    {
        return fn (FeePayment $existing): bool => $existing->payload_hash === $payment->hash();
    }
}
