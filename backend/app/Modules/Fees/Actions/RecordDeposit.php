<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\HandlesDeposits;
use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Calculation\BankRefKey;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\DepositKind;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Queries\DuplicateReference;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\Queries\NewestEnrolments;
use App\Modules\Fees\Support\DepositAccounts;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\People\Models\Enrolment;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\FormId;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Numbering\Numbering;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/**
 * Records a student's security deposit received (pilot plan B2.2a; spec 4.1, 4.2): one amount by one method into one
 * money account of the method's kind, with a gapless `DEP-` number of its own (Support\DepositNumbers) and its journal
 * (P24: the money account against Security deposits held for the student), in one transaction. It bills nothing and
 * writes no charge: a deposit is never fees owed, advance or income (R8). Needs fees.deposit.record (the
 * accountant's).
 *
 * Refused, before anything is written: a form id that is no UUID; nothing paid; an opening method; a transfer or
 * cheque with no number; no `fees.deposit` mapping in the school (`form`, `fees.deposit.not_set_up`); a student with
 * no enrolment, whose year has no fee calendar, or before fees are started; a date in the future or before the
 * switch-over; an account that is not a live money account of the method's kind; a month closed (unless posted on
 * today's date, D19) or missing. And the bank journal number (Review Focus 2, R22), unless the method is a cheque:
 * - on a standing deposit of the same student into the same account (`fees.deposit.reference_used`, naming it), tick
 *   or no tick; the unique index is the real check, and a racing insert it refuses is answered the same way;
 * - on a standing deposit of another student (`fees.deposit.reference_on_deposit`, naming it and the student) or on
 *   a standing fee receipt (`fees.deposit.reference_on_receipt`, naming it), unless the accountant ticked "the same
 *   transfer": a family pays the fees and the deposit, or siblings' deposits, in one transfer. These two are reads
 *   under the student's locks, not constraints (R22).
 *
 * Lock order (design 5.5, as RecordPayment): the student FOR KEY SHARE; with no fee enrolment, the newest enrolment
 * not void FOR SHARE and the fee enrolment made (EnsureFeeEnrolment); every fee enrolment of the student FOR UPDATE
 * (a fee payment of the student waits here too); for a number that is not a cheque's, the number's lock
 * (FeeEnrolmentLocks::bankReference(), step 6a: a deposit or fee payment of another student with the same number
 * waits here, B2.2a review F1); then the month (Periods::lockOpenOrToday), then the deposit number, then the
 * journal's. The form id's idempotency is Platform\Database\FormId.
 */
final readonly class RecordDeposit
{
    use HandlesDeposits;

    public const string AUDIT = 'fees.deposit.recorded';

    /** The index that keeps a bank journal number to one standing deposit per student and receiving account. */
    public const string REFERENCE_INDEX = 'fee_deposits_bank_ref_once';

    public const string PERIOD_CLOSED = 'fees.deposit.period_closed';

    public const string PERIOD_MISSING = 'fees.deposit.period_missing';

    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private EnsureFeeEnrolment $ensure,
        private BooksSetup $books,
        private DepositAccounts $accounts,
        private ChartAccounts $chart,
        private Periods $periods,
        private Numbering $numbering,
        private Poster $poster,
        private AuditWriter $audit,
    ) {}

    public function handle(RecordDepositInput $in): FeeDeposit
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::DEPOSIT_RECORD)->userId;
        [$in, $key] = self::checked($in);
        $hash = self::hash($in, $key);

        try {
            return FormId::replayOrRun(FeeDeposit::query(), $in->id, $hash, fn (): FeeDeposit => $this->record($in, $key, $hash, $userId),
                new FieldError('form', 'fees.deposit.changed'), new FieldError('form', 'fees.deposit.id_invalid'), new FieldError('form', 'fees.deposit.id_voided'));
        } catch (QueryException $e) {
            // Rolled back: what the other clerk committed can be read now.
            if (Violation::is($e, self::REFERENCE_INDEX) && $key !== null) {
                $first = self::standing($in->depositAccountId, $key)->firstWhere('student_id', $in->studentId);
                // Voided meanwhile: the number is free again, so the clerk saves once more (ruling R87).
                throw $first === null ? new FieldError('bank_ref', 'fees.deposit.reference_freed') : new FieldError('bank_ref', 'fees.deposit.reference_used', DuplicateReference::depositDetails($first));
            }

            throw $e;
        }
    }

    private function record(RecordDepositInput $in, ?string $key, string $hash, string $userId): FeeDeposit
    {
        // Asked first: with no account to hold it, nothing is locked or written (P24 posts to the mapping).
        $this->heldAccountId();
        $this->lockStudent($in->studentId, fn () => $this->ensureFeeEnrolment($in->studentId));

        $existing = FormId::replayed(FeeDeposit::query(), $in->id, $hash, new FieldError('form', 'fees.deposit.changed'), new FieldError('form', 'fees.deposit.id_voided'));
        if ($existing !== null) {
            return $existing;
        }
        // Step 6a (B2.2a review F1): the number's lock before any read of where it stands, so another student's
        // deposit or fee payment of the same number, saved at the same moment, is seen once it commits.
        if ($key !== null && $in->method !== PaymentMethod::Cheque) {
            FeeEnrolmentLocks::bankReference($this->current->require()->id, $in->depositAccountId, $key);
        }
        $this->checkFacts($in, $key);

        [$entryDate, $year] = $this->periods->lockOpenOrToday($in->receivedOn, $in->postOnToday, 'received_on', self::PERIOD_CLOSED, self::PERIOD_MISSING);
        $receiptNo = $this->nextNumber($year);

        $deposit = new FeeDeposit([
            'student_id' => $in->studentId,
            'kind' => DepositKind::Received,
            'amount' => $in->amount,
            'received_on' => $in->receivedOn->toDateString(),
            'entry_date' => $entryDate->toDateString(),
            'method' => $in->method,
            'deposit_account_id' => $in->depositAccountId,
            'bank_ref' => $key === null ? null : $in->bankRef,
            'bank_ref_key' => $key,
            'same_transfer' => $in->sameTransfer,
            'receipt_no' => $receiptNo,
            'payer_name' => $in->payerName,
            'note' => $in->note,
            'recorded_by_user_id' => $userId,
            'recorded_at' => now(),
            'payload_hash' => $hash,
        ]);
        $deposit->id = $in->id;
        $deposit->save();

        $this->poster->post(DepositReceived::request($deposit->id, $in->studentId, $in->depositAccountId, $in->amount, $entryDate, (string) __('fees.deposit.journal', ['receipt' => $receiptNo])));
        $this->audit->record(self::AUDIT, $deposit, after: [
            'receipt_no' => $receiptNo, 'student_id' => $in->studentId, 'amount' => $in->amount->chhetrum, 'method' => $in->method->value,
            'received_on' => $in->receivedOn->toDateString(), 'entry_date' => $entryDate->toDateString(), 'same_transfer' => $in->sameTransfer,
        ]);

        return $deposit;
    }

    /**
     * The input checked on its own: the id a UUID; the amount above nothing; a method a clerk records by; a number for
     * every method but cash (judged on its key; one typed for cash is not kept); payer and note trimmed. Returns the
     * input as it is recorded, with the number's key.
     *
     * @return array{RecordDepositInput, string|null}
     */
    private static function checked(RecordDepositInput $in): array
    {
        if (! Str::isUuid($in->id)) {
            throw new FieldError('form', 'fees.deposit.id_invalid');
        }
        if (! $in->amount->isPositive()) {
            throw new FieldError('amount', 'fees.deposit.amount_positive');
        }
        if (! $in->method->isReceived()) {
            throw new FieldError('method', 'fees.deposit.method_invalid');
        }
        $reference = null;
        $key = null;
        if ($in->method->needsReference()) {
            $reference = FieldInput::text($in->bankRef, new FieldError('bank_ref', 'fees.deposit.reference_invalid'));
            $key = BankRefKey::normalise((string) $reference);
            if ($key === '') {
                throw new FieldError('bank_ref', 'fees.deposit.reference_required');
            }
        }

        return [new RecordDepositInput(
            $in->id,
            $in->studentId,
            $in->amount,
            CalendarDay::of($in->receivedOn),
            $in->method,
            $in->depositAccountId,
            $reference,
            $in->sameTransfer,
            $in->postOnToday,
            FieldInput::text($in->payerName, new FieldError('payer_name', 'fees.deposit.payer_name_invalid')),
            FieldInput::text($in->note, new FieldError('note', 'fees.deposit.note_invalid'), FieldInput::MAX_LONG_TEXT),
        ), $key];
    }

    /** What was submitted under the id (design 5.3), as stored in `payload_hash`: everything but the id. */
    private static function hash(RecordDepositInput $in, ?string $key): string
    {
        return hash('sha256', (string) json_encode([
            'student_id' => $in->studentId,
            'amount' => $in->amount->chhetrum,
            'received_on' => $in->receivedOn->toDateString(),
            'method' => $in->method->value,
            'deposit_account_id' => $in->depositAccountId,
            'bank_ref' => $in->bankRef,
            'bank_ref_key' => $key,
            'same_transfer' => $in->sameTransfer,
            'post_on_today' => $in->postOnToday,
            'payer_name' => $in->payerName,
            'note' => $in->note,
        ]));
    }

    /** The facts under the locks: the date, the account, and the number on no other standing document (R22). */
    private function checkFacts(RecordDepositInput $in, ?string $key): void
    {
        $day = $in->receivedOn->toDateString();
        if ($day > $this->clock->today()->toDateString()) {
            throw new FieldError('received_on', 'fees.deposit.date_in_future');
        }
        $switchOver = $this->books->switchOverDate() ?? throw new FieldError('form', 'ledger.books.not_set_up');
        if ($day < $switchOver->toDateString()) {
            throw new FieldError('received_on', 'fees.deposit.before_switch_over');
        }
        $this->accounts->assertTakes($in->depositAccountId, $in->method->depositKind(),
            new FieldError('deposit_account_id', 'fees.deposit.deposit_account_invalid'), new FieldError('deposit_account_id', 'fees.deposit.deposit_account_kind'));

        if ($key === null || $in->method === PaymentMethod::Cheque) {
            return;
        }
        $standing = self::standing($in->depositAccountId, $key);
        $own = $standing->firstWhere('student_id', $in->studentId);
        if ($own !== null) {
            throw new FieldError('bank_ref', 'fees.deposit.reference_used', DuplicateReference::depositDetails($own));
        }
        if ($in->sameTransfer) {
            return;
        }
        $sibling = $standing->first();
        if ($sibling !== null) {
            throw new FieldError('bank_ref', 'fees.deposit.reference_on_deposit', DuplicateReference::depositDetails($sibling));
        }
        $receipt = DuplicateReference::standing($in->depositAccountId, $key);
        if ($receipt !== null) {
            throw new FieldError('bank_ref', 'fees.deposit.reference_on_receipt', [
                'receipt' => $receipt->receipt_no, 'date' => $receipt->received_on->translatedFormat(Column::DATE_FORMAT), 'amount' => $receipt->amount->format(),
            ]);
        }
    }

    /** @return Collection<int, FeeDeposit> the standing deposits, not cheques, into $accountId with the key $key */
    private static function standing(string $accountId, string $key): Collection
    {
        return DuplicateReference::standingDeposits($accountId, $key);
    }

    /**
     * The student's fee enrolment made when they have none (as RecordPayment's), on their newest enrolment not void,
     * read FOR SHARE first. Refused on the student when they have no such enrolment (or it was voided while this
     * waited), when its year has no fee calendar yet, or before fees are started.
     */
    private function ensureFeeEnrolment(string $studentId): void
    {
        $billed = Enrolment::query()->where('student_id', $studentId)->whereIn('id', FeeEnrolment::query()->select('enrolment_id'))->exists();
        if ($billed) {
            return;
        }
        $newest = NewestEnrolments::of($studentId) ?? throw new FieldError('student_id', 'fees.deposit.student_not_enrolled');
        $enrolment = Enrolment::query()->whereKey($newest->id)->sharedLock()->firstOrFail();
        try {
            $this->ensure->handle($enrolment);
        } catch (FieldError $refused) {
            throw EnsureFeeEnrolment::refusedAs($refused, [
                'fees.calendar.missing' => new FieldError('student_id', 'fees.deposit.no_fee_calendar'),
                'fees.start.not_started' => new FieldError('student_id', 'fees.deposit.fees_not_started'),
                'fees.enrolment.void' => new FieldError('student_id', 'fees.deposit.student_not_enrolled'),
            ], 'student_id');
        }
    }
}
