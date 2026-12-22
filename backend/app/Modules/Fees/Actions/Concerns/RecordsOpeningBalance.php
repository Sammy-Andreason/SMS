<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions\Concerns;

use App\Modules\Fees\Actions\EnsureFeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\Queries\NewestEnrolments;
use App\Modules\Fees\Queries\OpeningBalances;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Illuminate\Support\Str;

/**
 * What RecordOpeningArrears, RecordOpeningCredit and RecordOpeningDeposit share (C15; pilot plan B2.3): the
 * student's locks in the plan's order (design 5.5): the student FOR KEY SHARE, the enrolment FOR SHARE (the one named,
 * or the newest not void), its fee enrolment made with the defaults when it has none (EnsureFeeEnrolment), every fee
 * enrolment of the student FOR UPDATE; then, under them, one opening entry a student for arrears and credits
 * (`student_id`, `fees.opening.already_entered`: OpeningBalances::entered(); not for a deposit), and
 * the fee enrolment marked not billed when the accountant ticked it (ruling R5: a leaver who left before fees
 * started). The import's commit takes all of that for every row first and hands each row its enrolment, as locked
 * (`$locked`: review M4, simplify #15), so no row locks a student, an enrolment or a fee enrolment after another
 * row's month and numbers. Each class has `$lock` (Support\OpeningBalancesLock), `$periods` and `$ensure`.
 *
 * A student with no enrolment is refused (`student_id`, `fees.opening.no_enrolment`, ruling R5): the message says
 * how to give them one in People. Nothing here answers after a rollback, so all three run under Transactions::flat.
 */
trait RecordsOpeningBalance
{
    use ChangesFeeEnrolment;

    /** EnsureFeeEnrolment's refusal said for an opening entry, on $field (the import's pre-pass says it so too). */
    public static function ensureRefused(FieldError $refused, string $field): FieldError
    {
        return EnsureFeeEnrolment::refusedAs($refused, [
            'fees.calendar.missing' => new FieldError($field, 'fees.opening.no_fee_calendar'),
            'fees.start.not_started' => new FieldError('form', 'fees.opening.fees_not_started'),
            'fees.enrolment.void' => new FieldError($field, 'fees.opening.no_enrolment'),
        ], $field);
    }

    private static function checkAmount(Money $amount): void
    {
        if (! $amount->isPositive()) {
            throw new FieldError('amount', 'fees.opening.amount_positive');
        }
    }

    /**
     * The student's locks (above), or with $locked (the import's, taken already) none, and the checks made under
     * them; the enrolment the entry goes on. With $notBilled the fee enrolment is marked not billed, confirmed by
     * $userId; refused for an active enrolment (`not_billed`, `fees.opening.not_billed_active`): it is the accountant's
     * choice for a leaver, never inferred. Without $oneEntry the "one opening entry a student" check is left out: an
     * opening deposit (RecordOpeningDeposit, pilot plan B2.3) stands beside the student's arrears or credit, and has
     * its own check.
     */
    private function lockStudent(string $studentId, ?string $enrolmentId, bool $notBilled, string $userId, ?Enrolment $locked = null, bool $oneEntry = true): Enrolment
    {
        $field = $enrolmentId === null ? 'student_id' : 'enrolment_id';
        $enrolment = $locked ?? $this->lockEnrolment($studentId, $enrolmentId);
        if ($enrolment->status === EnrolmentStatus::Void) {
            throw new FieldError($field, 'fees.opening.no_enrolment');
        }
        if ($notBilled && $enrolment->status === EnrolmentStatus::Active) {
            throw new FieldError('not_billed', 'fees.opening.not_billed_active');
        }

        if ($locked === null) {
            try {
                $fees = $this->ensure->handle($enrolment);
            } catch (FieldError $refused) {
                throw self::ensureRefused($refused, $field);
            }
            FeeEnrolmentLocks::feeEnrolmentsOf([$studentId]);
        } else {
            // Made and locked FOR UPDATE by the import's pre-pass.
            $fees = FeeEnrolment::query()->where('enrolment_id', $enrolment->id)->sole();
        }

        if ($oneEntry && OpeningBalances::entered($studentId)) {
            throw new FieldError('student_id', 'fees.opening.already_entered');
        }
        if ($notBilled) {
            self::markNotBilled($fees, $userId);
        }

        return $enrolment;
    }

    /** The student FOR KEY SHARE, then the enrolment named, or the newest not void, FOR SHARE. */
    private function lockEnrolment(string $studentId, ?string $enrolmentId): Enrolment
    {
        if (! Str::isUuid($studentId) || FeeEnrolmentLocks::students([$studentId]) === []) {
            throw new FieldError('student_id', 'fees.opening.student_unknown');
        }
        if ($enrolmentId !== null) {
            $enrolment = Str::isUuid($enrolmentId) ? Enrolment::query()->whereKey($enrolmentId)->where('student_id', $studentId)->sharedLock()->first() : null;

            return $enrolment ?? throw new FieldError('enrolment_id', 'fees.opening.enrolment_unknown');
        }
        $newest = NewestEnrolments::of($studentId) ?? throw new FieldError('student_id', 'fees.opening.no_enrolment');

        return Enrolment::query()->whereKey($newest->id)->sharedLock()->firstOrFail();
    }
}
