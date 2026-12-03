<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions\Concerns;

use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\PeriodKind;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * What the Actions that change a student's fee setup share (SetFeePlan, SetBillingPeriod, AssignFeeHead,
 * EndFeeHead, SetPlanForMany): the fee enrolment locked FOR UPDATE (the row every money Action locks first, design
 * 5.5), a month checked to be a first of month, and the change confirmed: confirmed_by_user_id is who set it, so the
 * enrolment is no longer on the defaults, and its dues are generated after the commit. Each write is audited by
 * Auditable.
 */
trait ChangesFeeEnrolment
{
    private static function lockFeeEnrolment(FeeEnrolment $feeEnrolment): FeeEnrolment
    {
        return FeeEnrolment::query()->lockForUpdate()->findOrFail($feeEnrolment->id);
    }

    /** $month, when it is the first of a month; else the refusal under $field. */
    private static function firstOfMonth(CarbonImmutable $month, string $field): CarbonImmutable
    {
        return $month->day === 1 ? $month->startOfDay() : throw new FieldError($field, 'fees.enrolment.not_first_of_month');
    }

    /**
     * Marks the locked fee enrolment not billed, confirmed by $userId (C15: a leaver's opening entry, ruling R5;
     * simplify #20). Its dues are not generated after the commit: not billed generates nothing, and an opening entry
     * applies no advance (ruling C15-R2).
     */
    private static function markNotBilled(FeeEnrolment $locked, string $userId): void
    {
        $locked->fill(['period_kind' => PeriodKind::NotBilled, 'confirmed_by_user_id' => $userId])->save();
    }

    /**
     * Confirms the change, and has the enrolment's dues generated as of the school's today once the transaction
     * commits (design 3.7: at once, when the office saves a plan, a head or a billing period). A refusal of that run
     * never undoes the save (GenerateDues::afterCommit).
     */
    private static function confirm(FeeEnrolment $locked, string $userId): void
    {
        $locked->confirmed_by_user_id = $userId;
        $locked->save();

        GenerateDues::afterCommit($locked->enrolment_id, app(SchoolClock::class)->today());
    }
}
