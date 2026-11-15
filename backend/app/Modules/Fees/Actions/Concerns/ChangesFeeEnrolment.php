<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions\Concerns;

use App\Modules\Fees\Models\FeeEnrolment;
use App\Platform\Http\FieldError;
use Carbon\CarbonImmutable;

/**
 * What the Actions that change a student's fee setup share (SetFeePlan, SetBillingPeriod, AssignFeeHead,
 * EndFeeHead, SetPlanForMany): the fee enrolment locked FOR UPDATE (the row every money Action locks first, design
 * 5.5), a month checked to be a first of month, and the change confirmed: confirmed_by_user_id is who set it, so the
 * enrolment is no longer on the defaults. Each write is audited by Auditable.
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

    private static function confirm(FeeEnrolment $locked, string $userId): void
    {
        $locked->confirmed_by_user_id = $userId;
        $locked->save();
    }
}
