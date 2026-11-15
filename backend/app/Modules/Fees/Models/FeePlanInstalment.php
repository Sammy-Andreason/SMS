<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeePlanInstalmentFactory;
use App\Modules\Fees\FeePlan;
use App\Modules\School\Models\AcademicYear;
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
 * One instalment of a plan in an academic year's fee calendar (design 3.3): the whole months it covers, the day it
 * is issued (which may come before its months: billed ahead) and the day it is due. Written by CreateFeeCalendar
 * and RecreateFeeCalendar, its dates moved by SaveInstalment while no charge uses it (Support\CalendarUse).
 * Auditable writes `fees.instalment.created` and `.updated`.
 *
 * @property string $id
 * @property string $school_id
 * @property string $academic_year_id
 * @property FeePlan $plan
 * @property int $seq
 * @property CarbonImmutable $covers_from a first of month
 * @property CarbonImmutable $covers_to a last of month
 * @property CarbonImmutable $issue_on
 * @property CarbonImmutable $due_on
 * @property-read AcademicYear $academicYear
 */
#[Fillable(['academic_year_id', 'plan', 'seq', 'covers_from', 'covers_to', 'issue_on', 'due_on'])]
#[Classified(DataClass::Config)]
#[UseFactory(FeePlanInstalmentFactory::class)]
class FeePlanInstalment extends Model
{
    /** @use HasFactory<FeePlanInstalmentFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'fee_plan_instalments';

    /** @return BelongsTo<AcademicYear, $this> */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class, 'academic_year_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'plan' => FeePlan::class,
            'seq' => 'integer',
            'covers_from' => 'immutable_date',
            'covers_to' => 'immutable_date',
            'issue_on' => 'immutable_date',
            'due_on' => 'immutable_date',
        ];
    }
}
