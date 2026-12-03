<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\RecordsOpeningBalance;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Posting\OpeningArrears;
use App\Modules\Fees\Support\OpeningBalancesLock;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\People\Models\Enrolment;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;

/**
 * A student's opening arrears (design 3.16, D46; C15): what they owed in the old books on the switch-over date, as
 * one charge, `source = opening`, under the system head `opening_balance`, on the enrolment named or else the
 * student's newest one not void, issued on the switch-over date and due on its original due date (so it ages, and is
 * overdue, as it was); posted P2 (receivable against Opening balance equity, an opening journal); `fees.opening.arrears`
 * written. With $notBilled (a leaver who left before fees started, ruling R5) the fee enrolment is marked not billed
 * in the same transaction, so generation never charges them. fees.setup.manage.
 *
 * Refused: nothing owed (`amount`), no description (`description`), an original due date before 2000 or after the
 * switch-over date (`original_due_on`, `fees.opening.due_on_out_of_range`, review M8), the switch-over month closed (`form`,
 * `fees.opening.locked`), a student with no enrolment (`student_id`, `fees.opening.no_enrolment`: enrol them in
 * People and mark them left), not billed on an active enrolment, a second opening entry for the student
 * (Concerns\RecordsOpeningBalance). No reminder is sent for it unless the school asked (D53: StudentsInArrears).
 *
 * Lock order (design 5.5): the student FOR KEY SHARE, the enrolment FOR SHARE, the fee enrolments FOR UPDATE, the
 * switch-over month FOR SHARE, then the journal number. Held advance is not applied to it here (generation or Needs
 * attention does): an import of many rows would otherwise lock payments after another row's month and numbers.
 */
final readonly class RecordOpeningArrears
{
    use RecordsOpeningBalance;

    public const string AUDIT = 'fees.opening.arrears';

    public function __construct(
        private CurrentSchool $current,
        private OpeningBalancesLock $lock,
        private Periods $periods,
        private EnsureFeeEnrolment $ensure,
        private Poster $poster,
        private AuditWriter $audit,
    ) {}

    public function handle(string $studentId, ?string $enrolmentId, Money $amount, CarbonImmutable $originalDueOn, string $description, bool $notBilled = false): FeeCharge
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::SETUP)->userId;

        return Transactions::run(fn (): FeeCharge => $this->write($studentId, $enrolmentId, $amount, $originalDueOn, $description, $notBilled, $userId));
    }

    /**
     * The arrears written under the caller's transaction, as $userId (the import's commit, after it has checked the
     * uploader may still set fees up, and has taken every row's locks first: $locked is the row's enrolment as it locked it).
     */
    public function write(string $studentId, ?string $enrolmentId, Money $amount, CarbonImmutable $originalDueOn, string $description, bool $notBilled, string $userId, ?Enrolment $locked = null): FeeCharge
    {
        Transactions::requireTransaction('RecordOpeningArrears::write()');
        self::checkAmount($amount);
        $description = trim($description);
        if ($description === '') {
            throw new FieldError('description', 'fees.opening.description_required');
        }
        $switchOver = $this->lock->open();
        if (! OpeningBalancesLock::dueOnTaken($originalDueOn, $switchOver)) {
            throw new FieldError('original_due_on', 'fees.opening.due_on_out_of_range');
        }
        $enrolment = $this->lockStudent($studentId, $enrolmentId, $notBilled, $userId, $locked);
        $head = FeeHead::query()->where('system_key', FeeHead::OPENING_BALANCE)->firstOrFail();
        $this->periods->lockOpen($switchOver);

        $charge = FeeCharge::query()->create([
            'student_id' => $studentId,
            'enrolment_id' => $enrolment->id,
            'fee_head_id' => $head->id,
            'source' => ChargeSource::Opening,
            'basis' => $head->basis,
            'amount' => $amount,
            'issued_on' => $switchOver->toDateString(),
            'due_on' => CalendarDay::of($originalDueOn)->toDateString(),
            'description' => $description,
        ]);
        $this->poster->post(OpeningArrears::request($charge->id, $studentId, $amount, $switchOver, $description));
        $this->audit->record(self::AUDIT, $charge, after: [
            'amount' => $amount->chhetrum, 'due_on' => $charge->due_on->toDateString(), 'issued_on' => $switchOver->toDateString(), 'not_billed' => $notBilled, 'by' => $userId,
        ]);

        return $charge;
    }
}
