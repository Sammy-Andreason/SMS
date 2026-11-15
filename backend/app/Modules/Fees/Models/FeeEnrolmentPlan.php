<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeeEnrolmentPlanFactory;
use App\Modules\Fees\FeePlan;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A fee enrolment's plan from a month (design 3.5, D5, D6): in force from effective_from until the next row's month.
 * Written by EnsureFeeEnrolment, SetFeePlan and SetPlanForMany. Auditable writes `fees.enrolment_plan.created` and
 * `.updated`.
 *
 * @property string $id
 * @property string $school_id
 * @property string $fee_enrolment_id
 * @property FeePlan $plan
 * @property CarbonImmutable $effective_from a first of month
 * @property-read FeeEnrolment $feeEnrolment
 */
#[Fillable(['fee_enrolment_id', 'plan', 'effective_from'])]
#[Classified(DataClass::Config)]
#[UseFactory(FeeEnrolmentPlanFactory::class)]
class FeeEnrolmentPlan extends Model
{
    /** @use HasFactory<FeeEnrolmentPlanFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'fee_enrolment_plans';

    /** @return BelongsTo<FeeEnrolment, $this> */
    public function feeEnrolment(): BelongsTo
    {
        return $this->belongsTo(FeeEnrolment::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['plan' => FeePlan::class, 'effective_from' => 'immutable_date'];
    }
}
