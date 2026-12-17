<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeeScheduleVersionFactory;
use App\Modules\Fees\ScheduleStatus;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Money\Money;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A version of an academic year's fee schedule (design 3.3): its prices (lines) and plan discounts (terms) from an
 * effective month. A draft is edited (SaveScheduleDraft) and then published once (PublishSchedule), after which the
 * database refuses any change to it, its lines or its terms. Started by StartScheduleDraft. Auditable writes
 * `fees.schedule.created`, `.updated` and, on publishing, `fees.schedule.published`.
 *
 * @property string $id
 * @property string $school_id
 * @property string $academic_year_id
 * @property Carbon $effective_from first of month; a draft's is provisional (its year's first month)
 * @property ScheduleStatus $status
 * @property Carbon|null $published_at
 * @property string|null $published_by_user_id
 * @property-read AcademicYear $academicYear
 * @property-read Collection<int, FeeScheduleLine> $lines
 * @property-read Collection<int, FeeSchedulePlanTerm> $terms
 */
#[Fillable(['academic_year_id', 'effective_from', 'status', 'published_at', 'published_by_user_id'])]
#[Classified(DataClass::Config)]
#[UseFactory(FeeScheduleVersionFactory::class)]
class FeeScheduleVersion extends Model
{
    /** @use HasFactory<FeeScheduleVersionFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'fee_schedule_versions';

    public function isDraft(): bool
    {
        return $this->status === ScheduleStatus::Draft;
    }

    /** @return BelongsTo<AcademicYear, $this> */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class, 'academic_year_id');
    }

    /** @return HasMany<FeeScheduleLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(FeeScheduleLine::class, 'fee_schedule_version_id');
    }

    /** @return HasMany<FeeSchedulePlanTerm, $this> */
    public function terms(): HasMany
    {
        return $this->hasMany(FeeSchedulePlanTerm::class, 'fee_schedule_version_id');
    }

    /**
     * Its plan discounts, by FeePlan value (from the terms, loaded once).
     *
     * @return array<string, string>
     */
    public function rates(): array
    {
        $rates = [];
        foreach ($this->terms as $term) {
            $rates[$term->plan->value] = $term->discount_rate;
        }

        return $rates;
    }

    /**
     * Its plans' pay-by days, by FeePlan value (from the terms, loaded once): null where the discount is taken at issue.
     *
     * @return array<string, int|null>
     */
    public function payBy(): array
    {
        $days = [];
        foreach ($this->terms as $term) {
            $days[$term->plan->value] = $term->pay_by_days;
        }

        return $days;
    }

    /**
     * Its prices as PriceVersion and the screen read them (from the lines, loaded once).
     *
     * @return list<array{id: string, head_id: string, class_id: string|null, amount: Money}>
     */
    public function priceLines(): array
    {
        return array_values($this->lines->map(fn (FeeScheduleLine $line): array => [
            'id' => $line->id, 'head_id' => $line->fee_head_id, 'class_id' => $line->class_id, 'amount' => $line->amount,
        ])->all());
    }

    /** @return array<string, string> publishing is its own event, `fees.schedule.published` */
    protected function auditStatusVerbs(): array
    {
        return [ScheduleStatus::Published->value => 'published'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'effective_from' => 'date',
            'status' => ScheduleStatus::class,
            'published_at' => 'datetime',
        ];
    }
}
