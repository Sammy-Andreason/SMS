<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeClassAcceptance;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\People\Models\Enrolment;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\Eloquent\Builder;

/**
 * Accepts a charge priced for another class than its enrolment's (after ChangeClass, design 4.3, O9) as it is: one of
 * the two answers of the Needs attention worklist's class corrections (the other is CorrectClassPrice).
 * fees.charge.adjust, with a reason. Recorded for the class the enrolment is in now (FeeClassAcceptance), so the
 * worklist no longer lists the charge while the enrolment is in that class; one accepted for a class stays accepted for
 * it (review M7: a move away and back does not list it again), unless another class was dealt with since (re-review
 * P2: then the latest record answers). Nothing moves in the books.
 * `fees.charge.price_accepted` (subject the charge).
 *
 * Refused: a blank reason (`reason`, `fees.class_price.reason_required`); a charge not priced for another class than
 * its enrolment's now, a void enrolment's included (`charge`, `fees.class_price.same_class`;
 * FeeCharge::pricedForAnotherClass). Accepting it again returns the acceptance there is (read under the locks: a
 * second click accepts once).
 *
 * Lock order (design 5.5): the student FOR KEY SHARE, the student's fee enrolments FOR UPDATE.
 */
final readonly class AcceptClassPrice
{
    public const string AUDIT = 'fees.charge.price_accepted';

    public function __construct(private CurrentSchool $current, private AuditWriter $audit) {}

    public function handle(FeeCharge $charge, string $reason): FeeClassAcceptance
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::CHARGE_ADJUST)->userId;
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.class_price.reason_required'));

        return Transactions::run(function () use ($charge, $reason, $userId): FeeClassAcceptance {
            FeeEnrolmentLocks::students([$charge->student_id]);
            FeeEnrolmentLocks::feeEnrolmentsOf([$charge->student_id]);
            $classId = self::otherClassOf($charge);

            $dealt = self::dealtWith($charge, $classId);
            if ($dealt !== null) {
                return $dealt;
            }

            $accepted = FeeClassAcceptance::query()->create(['fee_charge_id' => $charge->id, 'class_id' => $classId, 'reason' => $reason, 'by_user_id' => $userId]);
            $this->audit->record(self::AUDIT, $charge, after: ['class_id' => $classId, 'priced_for_class_id' => $charge->scheduleLine?->class_id, 'acceptance_id' => $accepted->id], reason: $reason);

            return $accepted;
        });
    }

    /**
     * How $charge was dealt with for $classId, when it was: its latest acceptance or correction that stands (one whose
     * request was rejected does not: re-review N1), of any class, when that is for $classId (P2: a charge back in a class
     * it was dealt with for once, after another was dealt with since, is not). Read under the caller's locks.
     */
    public static function dealtWith(FeeCharge $charge, string $classId): ?FeeClassAcceptance
    {
        $latest = FeeClassAcceptance::query()->where('fee_charge_id', $charge->id)
            ->where(fn (Builder $standing) => $standing->whereNull('fee_adjustment_request_id')
                ->orWhereNotIn('fee_adjustment_request_id', FeeAdjustmentRequest::query()->where('status', AdjustmentRequestStatus::Rejected)->select('id')))
            ->orderByDesc('id')->first();

        return $latest?->class_id === $classId ? $latest : null;
    }

    /**
     * The class $charge's enrolment is in now, when the charge is priced for another (FeeCharge::pricedForAnotherClass);
     * refused (`charge`, `fees.class_price.same_class`) otherwise. Read under the caller's locks.
     */
    public static function otherClassOf(FeeCharge $charge): string
    {
        if (! FeeCharge::query()->whereKey($charge->id)->pricedForAnotherClass()->exists()) {
            throw new FieldError('charge', 'fees.class_price.same_class');
        }

        return Enrolment::query()->findOrFail($charge->enrolment_id)->class_id;
    }

    /**
     * Whether a dearer correction of $charge stands (its difference charge posted): correcting it again to a cheaper
     * price cancels on the charge itself, not on that difference charge (C11 re-review Q3: the dialog says so).
     */
    public static function hasDearerCorrection(FeeCharge $charge): bool
    {
        return FeeClassAcceptance::query()->where('fee_charge_id', $charge->id)->where('corrected', true)->whereNotNull('difference_charge_id')->exists();
    }
}
