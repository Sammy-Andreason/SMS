<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeeEnrolmentHeadFactory;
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
 * A head that applies to selected students, billed to this one (design 3.5, D9: Hostel, Mess) from from_month and,
 * once ended, to to_month (both firsts of months; to_month the last month billed, included). Written by
 * AssignFeeHead and EndFeeHead. Auditable writes `fees.enrolment_head.created` and `.updated`.
 *
 * @property string $id
 * @property string $school_id
 * @property string $fee_enrolment_id
 * @property string $fee_head_id
 * @property CarbonImmutable $from_month
 * @property CarbonImmutable|null $to_month
 * @property-read FeeEnrolment $feeEnrolment
 * @property-read FeeHead $head
 */
#[Fillable(['fee_enrolment_id', 'fee_head_id', 'from_month', 'to_month'])]
#[Classified(DataClass::Config)]
#[UseFactory(FeeEnrolmentHeadFactory::class)]
class FeeEnrolmentHead extends Model
{
    /** @use HasFactory<FeeEnrolmentHeadFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'fee_enrolment_heads';

    /** @return BelongsTo<FeeEnrolment, $this> */
    public function feeEnrolment(): BelongsTo
    {
        return $this->belongsTo(FeeEnrolment::class);
    }

    /** @return BelongsTo<FeeHead, $this> */
    public function head(): BelongsTo
    {
        return $this->belongsTo(FeeHead::class, 'fee_head_id');
    }

    /** Whether the assignment covers $month (a first of month). */
    public function covers(CarbonImmutable $month): bool
    {
        $day = $month->toDateString();

        return $this->from_month->toDateString() <= $day && ($this->to_month === null || $this->to_month->toDateString() >= $day);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['from_month' => 'immutable_date', 'to_month' => 'immutable_date'];
    }
}
