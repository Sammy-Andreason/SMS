<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Input\CheckedPayment;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordPaymentInput;
use App\Modules\Fees\Calculation\AllocationResult;
use App\Modules\Fees\Calculation\Allocator;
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
use App\Modules\Fees\Queries\NewestEnrolments;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Support\DepositAccounts;
use App\Modules\Fees\Support\ReceiptNumbers;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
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
use App\Platform\Ui\BankLines;
use App\Platform\Ui\BankLineSave;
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
 * payment (design 5.3). Opened from a bank statement line ($fromLine), that line's bank row next (Banking's lock order
 * step 5, through the Platform's BankLines): a line matched or set aside already is refused (`form|ui.bank_line.done`),
 * and so is another account than its bank (`deposit_account_id|fees.payment.line_bank_fixed`); the payment is matched
 * to the line before the transaction ends (live re-test N9). For a number that is not a cheque's, the number's lock
 * next (FeeEnrolmentLocks::bankReference(), step 6a: a deposit of another student with the same number waits here,
 * B2.2a review F1). Then the month locked open, then the receipt number, before the journal's (Counter order).
 * The new payment's own row is locked by the allocations' line check (its own, seen by nobody else). A plan discount
 * the payment earns (SettlePlanDiscount, pilot plan F2.2) is given after its journal, on the entry date, and takes no
 * lock of its own: its P23 posts in the month already held, numbered after the payment's journal.
 *
 * The duplicate index is the real check of a reference: one saved at the same moment by another clerk makes the
 * insert fail, answered after the rollback as DuplicateBankReference with that receipt. That answer needs the
 * savepoint, so this is never run under Transactions::flat. The form id's idempotency is Platform\Database\FormId. The entry date is the bank's date, or today's for a
 * closed month when the clerk asks (Periods::lockOpenOrToday(), D19).
 */
final readonly class RecordPayment
{
    public const string AUDIT = 'fees.payment.recorded';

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
        private DepositAccounts $accounts,
        private Periods $periods,
        private Numbering $numbering,
        private Poster $poster,
        private AuditWriter $audit,
        private BankLines $bankLines,
        private SettlePlanDiscount $discounts,
    ) {}

    /** $fromLine: the bank statement line the form was opened from, held and matched here (live re-test N9). */
    public function handle(RecordPaymentInput $in, ?BankLineSave $fromLine = null): FeePayment
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::PAYMENT_RECORD)->userId;
        $payment = CheckedPayment::of($in);

        try {
            // The form's id (FormId::replayOrRun): a double submit is the payment it recorded, another payload under the
            // id is refused, and so is a payment since voided (phase E review I4), never answered as recorded.
            return FormId::replayOrRun(FeePayment::query(), $payment->id, $payment->hash(), fn (): FeePayment => $this->record($payment, $userId, $fromLine),
                new FieldError('form', 'fees.payment.changed'), new FieldError('form', 'fees.payment.id_invalid'), new FieldError('form', 'fees.payment.id_voided'));
        } catch (QueryException $e) {
            // Rolled back: what the other clerk committed can be read now.
            if (Violation::is($e, self::REFERENCE_INDEX) && $payment->bankRefKey !== null) {
                $first = DuplicateReference::standing($payment->depositAccountId, $payment->bankRefKey);
                // Voided meanwhile: the number is free again, so the clerk saves once more.
                throw $first === null ? new FieldError('bank_ref', 'fees.payment.reference_freed') : DuplicateBankReference::of($first);
            }

            throw $e;
        }
    }

    private function record(CheckedPayment $payment, string $userId, ?BankLineSave $fromLine): FeePayment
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

        // Lock order step 5: the statement line it was opened from, its bank locked until it is matched below; a line
        // matched or set aside already is refused, and so is another account than the line's bank (live re-test N6, N9).
        $lineBank = $this->bankLines->hold($fromLine);
        if ($lineBank !== null && $payment->depositAccountId !== $lineBank) {
            throw new FieldError('deposit_account_id', 'fees.payment.line_bank_fixed');
        }
        // Step 6a (B2.2a review F1): the number's lock before any read of where it stands, so a deposit of another
        // student with the same number, saved at the same moment, is seen once it commits.
        if ($payment->bankRefKey !== null && $payment->method !== PaymentMethod::Cheque) {
            FeeEnrolmentLocks::bankReference($this->current->require()->id, $payment->depositAccountId, $payment->bankRefKey);
        }
        $this->checkFacts($payment);

        $allocations = [];
        $open = Outstanding::openCharges($studentIds);
        foreach ($payment->lines as $line) {
            $allocations[$line->studentId] = Allocator::allocate($line->amount, $open[$line->studentId] ?? [], $payment->receivedOn, $line->manualSplit, $payment->field($line->studentId, 'allocation'));
        }

        // The bank's date, or today's when its month is closed and the clerk asked (D19), its month locked open (step 7);
        // a refusal is on received_on (closed, or in no month of the books), today's month closed the ledger's own.
        [$entryDate, $year] = $this->periods->lockOpenOrToday($payment->receivedOn, $payment->postOnToday, 'received_on', self::PERIOD_CLOSED, self::PERIOD_MISSING);
        $receiptNo = $this->numbering->formatted(ReceiptNumbers::COUNTER, ReceiptNumbers::FORMAT, $year)->number;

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
        // A plan discount earned by this money (pilot plan F2.2: P23 on the entry date, under the locks held here), on the
        // charges it placed money on and every charge of its students with an offer (F2.2 review I1).
        $settled = SettlePlanDiscount::offeredTo(array_keys($allocations));
        foreach ($allocations as $result) {
            array_push($settled, ...array_column($result->allocations, 'chargeId'));
        }
        $this->discounts->handle($settled, $entryDate, $userId);
        $this->audit->record(self::AUDIT, $record, after: [
            'receipt_no' => $receiptNo, 'amount' => $record->amount->chhetrum, 'method' => $payment->method->value, 'received_on' => $payment->receivedOn->toDateString(), 'entry_date' => $entryDate->toDateString(),
            'students' => count($payment->lines), 'advance' => Money::sum(array_map(fn (AllocationResult $result): Money => $result->advance, $allocations))->chhetrum,
            // The clerk's "the same transfer" (R22): the payment has no column for it (R91), so its audit keeps it.
            'same_transfer' => $payment->sameTransfer,
        ]);
        $this->bankLines->match($fromLine, PaymentRecorded::SOURCE_TYPE, $record->id, $entryDate, $record->amount);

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
        $this->accounts->assertTakes($payment->depositAccountId, $payment->method->depositKind(),
            new FieldError('deposit_account_id', 'fees.payment.deposit_account_invalid'), new FieldError('deposit_account_id', 'fees.payment.deposit_account_kind'));
        if ($payment->bankRefKey !== null && $payment->method !== PaymentMethod::Cheque) {
            $first = DuplicateReference::standing($payment->depositAccountId, $payment->bankRefKey);
            if ($first !== null) {
                throw DuplicateBankReference::of($first);
            }
            $deposit = $payment->sameTransfer ? null : DuplicateReference::standingDeposits($payment->depositAccountId, $payment->bankRefKey)->first();
            if ($deposit !== null) {
                throw new FieldError('bank_ref', 'fees.payment.reference_on_deposit', DuplicateReference::depositDetails($deposit));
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
            $newest = NewestEnrolments::of($studentId) ?? throw new FieldError($payment->field($studentId, 'student_id'), 'fees.payment.student_not_enrolled');
            $enrolments[$studentId] = Enrolment::query()->whereKey($newest->id)->sharedLock()->firstOrFail();
        }

        foreach ($enrolments as $studentId => $enrolment) {
            $field = $payment->field($studentId, 'student_id');
            try {
                $this->ensure->handle($enrolment);
            } catch (FieldError $refused) {
                throw EnsureFeeEnrolment::refusedAs($refused, [
                    'fees.calendar.missing' => new FieldError($field, 'fees.payment.no_fee_calendar'),
                    'fees.start.not_started' => new FieldError($field, 'fees.payment.fees_not_started'),
                    // Voided while this waited for its share lock: no enrolment to take fees for now.
                    'fees.enrolment.void' => new FieldError($field, 'fees.payment.student_not_enrolled'),
                    // The default plan has no rows in the year's calendar (an ended year's opening arrears, R41): said
                    // on the student's line, the form having no plan field (final review B, M10).
                    'fees.enrolment.plan_not_in_calendar' => new FieldError($field, 'fees.enrolment.plan_not_in_calendar', $refused->replace),
                ]);
            }
        }
    }

    /**
     * The payment already recorded under the id when its payload hash matches (a double submit); one under the id
     * with another payload is refused (`form`, `fees.payment.changed`), one since voided too (`form`,
     * `fees.payment.id_voided`); null when there is none (FormId::replayed).
     */
    private static function same(CheckedPayment $payment): ?FeePayment
    {
        return FormId::replayed(FeePayment::query(), $payment->id, $payment->hash(), new FieldError('form', 'fees.payment.changed'), new FieldError('form', 'fees.payment.id_voided'));
    }
}
