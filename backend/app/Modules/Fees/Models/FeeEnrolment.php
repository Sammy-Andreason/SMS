<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeeEnrolmentFactory;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\PeriodKind;
use App\Modules\People\Models\Enrolment;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The fee side of one enrolment (design 3.5): the months it is billed (billing_from, the first of the first month,
 * to billing_to, the last day of the last), what was agreed (period_kind, D7), its plans from a month and the heads
 * billed to this student only. Made lazily, with the defaults, by EnsureFeeEnrolment; changed by SetFeePlan,
 * SetBillingPeriod, AssignFeeHead, EndFeeHead and SetPlanForMany, each of which sets confirmed_by_user_id (null:
 * still on the defaults). Every money Action locks this row first (design 5.5). Auditable writes
 * `fees.enrolment.created` and `.updated`.
 *
 * @property string $id
 * @property string $school_id
 * @property string $enrolment_id
 * @property CarbonImmutable $billing_from a first of month
 * @property CarbonImmutable $billing_to a last of month
 * @property PeriodKind $period_kind
 * @property string|null $confirmed_by_user_id
 * @property string|null $note
 * @property-read Enrolment $enrolment
 * @property-read Collection<int, FeeEnrolmentPlan> $plans
 * @property-read Collection<int, FeeEnrolmentHead> $heads
 */
#[Fillable(['enrolment_id', 'billing_from', 'billing_to', 'period_kind', 'confirmed_by_user_id', 'note'])]
#[Classified(DataClass::Master)]
#[UseFactory(FeeEnrolmentFactory::class)]
class FeeEnrolment extends Model
{
    /** @use HasFactory<FeeEnrolmentFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'fee_enrolments';

    /** @return BelongsTo<Enrolment, $this> */
    public function enrolment(): BelongsTo
    {
        return $this->belongsTo(Enrolment::class);
    }

    /** @return HasMany<FeeEnrolmentPlan, $this> */
    public function plans(): HasMany
    {
        return $this->hasMany(FeeEnrolmentPlan::class);
    }

    /** @return HasMany<FeeEnrolmentHead, $this> */
    public function heads(): HasMany
    {
        return $this->hasMany(FeeEnrolmentHead::class);
    }

    /** The plan in force for $month: the row with the greatest effective_from on or before it (none before the first). */
    public function planFor(CarbonImmutable $month): ?FeePlan
    {
        $day = $month->toDateString();

        return $this->plans->filter(fn (FeeEnrolmentPlan $row): bool => $row->effective_from->toDateString() <= $day)
            ->sortByDesc(fn (FeeEnrolmentPlan $row): string => $row->effective_from->toDateString())
            ->first()?->plan;
    }

    /** Whether $month (a first of month) is one of the months billed. */
    public function bills(CarbonImmutable $month): bool
    {
        return $month->toDateString() >= $this->billing_from->toDateString() && $month->toDateString() <= $this->billing_to->toDateString();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'billing_from' => 'immutable_date',
            'billing_to' => 'immutable_date',
            'period_kind' => PeriodKind::class,
        ];
    }
}
