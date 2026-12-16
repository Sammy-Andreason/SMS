<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Calculation\BankRefKey;
use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Queries\ClaimJournal;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Files\FileStore;
use App\Platform\Files\UploadRefused;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;

/**
 * A parent sends proof of a fee payment from the app (F4; P11 to P15): a claim for one of their children, waiting for
 * accounts to check it against the bank (F5). Needs `fees.claim.create`; the sender is the caller's guardian record
 * linked now to the child (the first by id when the caller is two). Checked in this order, each refusal on its field:
 *  1. the method is mBoB or MPay; the amount a positive amount (more than is owed is taken: the rest becomes advance
 *     when it is confirmed);
 *  2. the journal number, once spaces and dashes are taken out, is 5 to 12 digits (as typed, at most 40 characters);
 *  3. the day paid is a date, not after today, not more than 120 days back, and not before the books' switch-over;
 *  4. the journal number is not taken (ClaimJournal): else 409 `fees.duplicate_journal_number`, naming only the day it
 *     was first used; when the caller's own guardian record sent the waiting claim that holds it, the detail says so
 *     and to call accounts if one transfer paid for more than one child (Phase F review I3, P106; never for a claim
 *     another family or another guardian record sent);
 *  5. a screenshot, a JPEG, PNG or WebP picture, stored re-encoded (FileStore::putImage);
 *  6. a note of at most 500 characters, trimmed, if any.
 *
 * The API creates with the phone's id (CreatesWithClientId): it calls fill() inside the trait's create, and answers a
 * second waiting claim with the same number saved at the same moment through refuseTaken(). handle() is fill and save
 * with no client id: no production code calls it; it is the rule tests' seam (PaymentClaimTest, P100).
 */
final readonly class SendPaymentClaim
{
    /** How far back a payment may be claimed from the app (the prototype's date picker, P12). */
    public const int MAX_DAYS_BACK = 120;

    /** The longest note a claim carries. */
    public const int MAX_NOTE = 500;

    /** The longest journal number kept as typed. */
    public const int MAX_JOURNAL_TYPED = 40;

    /** The partial unique index that holds a waiting claim's journal number. */
    public const string WAITING_JOURNAL_ONCE = 'fee_payment_claims_waiting_journal_once';

    public function __construct(private SchoolClock $clock, private BooksSetup $books, private FileStore $files) {}

    /**
     * fill() and save, in one transaction: the claim, or the refusal with nothing stored. The rule tests' seam: the API
     * goes through fill() inside CreatesWithClientId instead, and its own tests cover that path (P100).
     *
     * @param  array<string, mixed>  $input  amount, method, journal_number, paid_on, note
     */
    public function handle(Student $student, array $input, ?UploadedFile $screenshot): FeePaymentClaim
    {
        return Transactions::run(function () use ($student, $input, $screenshot): FeePaymentClaim {
            $claim = new FeePaymentClaim;
            $this->fill($claim, $student, $input, $screenshot);
            try {
                $claim->getConnection()->transaction(fn (): bool => $claim->save());
            } catch (UniqueConstraintViolationException $e) {
                $this->refuseTaken($e, $claim);
            }

            return $claim;
        });
    }

    /**
     * Checks $input (the class comment's order) and sets the new claim's fields, not its id; stores the screenshot
     * but saves no claim.
     *
     * @param  array<string, mixed>  $input
     */
    public function fill(FeePaymentClaim $claim, Student $student, array $input, ?UploadedFile $screenshot): void
    {
        $access = AccessContext::require(FeesPermission::CLAIM_CREATE);
        $sender = GuardianStudent::query()->current()
            ->where('student_id', $student->id)
            ->whereIn('guardian_id', $access->guardianIds)
            ->orderBy('guardian_id')
            ->value('guardian_id');
        if (! is_string($sender)) {
            // Not the caller's child: the route's ChildGuard says the same, and nothing more.
            throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND);
        }

        $method = $this->method($input['method'] ?? null);
        $amount = $this->amount($input['amount'] ?? null);
        [$typed, $key] = $this->journal($input['journal_number'] ?? null);
        $paidOn = $this->paidOn($input['paid_on'] ?? null);

        $this->refuseIfTaken($key, $access->guardianIds);

        if ($screenshot === null) {
            throw new FieldError('screenshot', 'fees.claim.screenshot_required');
        }
        $note = FieldInput::text($input['note'] ?? null, new FieldError('note', 'fees.claim.note_too_long'), self::MAX_NOTE);

        try {
            $file = $this->files->putImage($screenshot, 'fees');
        } catch (UploadRefused $e) {
            // The store refuses on `file`; the app's field is `screenshot`. putImage() refuses with no other key.
            throw match ($e->messageKey) {
                'files.not_an_image' => new FieldError('screenshot', 'files.not_an_image'),
                'files.too_large' => new FieldError('screenshot', 'files.too_large'),
                'files.image_too_large' => new FieldError('screenshot', 'files.image_too_large'),
                'files.unreadable' => new FieldError('screenshot', 'files.unreadable'),
                default => $e,
            };
        }

        $claim->fill([
            'student_id' => $student->id,
            'sent_by_guardian_id' => $sender,
            'amount' => $amount,
            'method' => $method,
            'journal_number' => $typed,
            'journal_key' => $key,
            'paid_on' => $paidOn->toDateString(),
            'screenshot_file_id' => $file->id,
            'note' => $note,
            'status' => ClaimStatus::Waiting,
            'sent_at' => $this->clock->now(),
        ]);
    }

    /**
     * Answers the save of $claim that broke the one-waiting-claim-per-number index (another claim with the number was
     * saved at the same moment) as step 4 would have, reading the number's first use again; rethrows anything else.
     */
    public function refuseTaken(UniqueConstraintViolationException $e, ?FeePaymentClaim $claim): never
    {
        if ($claim === null || $e->index !== self::WAITING_JOURNAL_ONCE) {
            throw $e;
        }

        $this->refuseIfTaken($claim->journal_key, AccessContext::require(FeesPermission::CLAIM_CREATE)->guardianIds);

        // The other claim was checked and rejected in between: nothing to name, so the save's own failure stands.
        throw $e;
    }

    /** @param  list<string>  $guardianIds  the caller's guardian records */
    private function refuseIfTaken(string $key, array $guardianIds): void
    {
        $first = ClaimJournal::firstUse($key);
        if ($first !== null) {
            throw new Problem(409, ProblemCodes::FEES_DUPLICATE_JOURNAL_NUMBER, extra: ['first_used_on' => $first->toDateString()], replace: ['date' => $first->translatedFormat('j M Y')],
                detailKey: ClaimJournal::waiting($key, $guardianIds) ? 'fees.duplicate_journal_number_own' : null);
        }
    }

    private function method(mixed $value): PaymentMethod
    {
        $method = is_string($value) ? PaymentMethod::tryFrom($value) : null;

        return in_array($method, [PaymentMethod::Mbob, PaymentMethod::Mpay], true) ? $method : throw new FieldError('method', 'fees.claim.method_invalid');
    }

    private function amount(mixed $value): Money
    {
        $invalid = new FieldError('amount', 'fees.claim.amount_invalid');
        try {
            $amount = is_string($value) ? Money::parse($value) : throw $invalid;
        } catch (InvalidAmount) {
            throw $invalid;
        }

        return $amount->isPositive() ? $amount : throw $invalid;
    }

    /**
     * The journal number as typed (trimmed) and its key: 5 to 12 digits once spaces and dashes are out (P11).
     *
     * @return array{string, string}
     */
    private function journal(mixed $value): array
    {
        $invalid = new FieldError('journal_number', 'fees.claim.journal_invalid');
        $typed = FieldInput::requiredText($value, $invalid, self::MAX_JOURNAL_TYPED);
        $key = BankRefKey::normalise($typed);

        return preg_match('/\A[0-9]{5,12}\z/', $key) === 1 ? [$typed, $key] : throw $invalid;
    }

    private function paidOn(mixed $value): CarbonImmutable
    {
        $day = CarbonImmutable::parse(FieldInput::requiredDate($value, new FieldError('paid_on', 'fees.claim.paid_on_invalid')));
        $today = $this->clock->today();

        if ($day->toDateString() > $today->toDateString()) {
            throw new FieldError('paid_on', 'fees.claim.paid_on_future');
        }
        if ($day->toDateString() < $today->subDays(self::MAX_DAYS_BACK)->toDateString()) {
            throw new FieldError('paid_on', 'fees.claim.paid_on_too_old');
        }
        // No books yet means no day is inside them (RecordPayment would refuse the payment at confirm too).
        $switchOver = $this->books->switchOverDate();
        if ($switchOver === null || $day->toDateString() < $switchOver->toDateString()) {
            throw new FieldError('paid_on', 'fees.claim.paid_before_books');
        }

        return $day;
    }
}
