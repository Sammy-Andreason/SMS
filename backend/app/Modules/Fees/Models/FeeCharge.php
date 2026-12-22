<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\Database\Factories\FeeChargeFactory;
use App\Modules\Fees\FeeBasis;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * What a student is charged (design 3.6): one head, for one enrolment, from a source (ChargeSource), covering its
 * months (both null for a charge with no months) and counting them (`months`: a plan charge's; null for a once
 * charge, which is the head's whole price, D21), priced from a calendar row and a schedule line, with its unit and
 * whole amounts and the days it is issued and due. Insert-only (a Fact): never changed or removed, so it is not
 * Auditable; its journal (P1, `fees.charge`, its id, `issued`) is its record. What is still owed on it is computed
 * (Queries\Outstanding), never stored. Written by GenerateDues (C5b).
 *
 * A plan charge whose plan term asks for payment in time (pilot plan F2.1, R29) is issued at the full price and carries
 * the offer it was issued with: `plan_discount_amount`, `plan_discount_rate` and `plan_discount_by` (its issue day plus
 * the term's days). The columns are written once, like the rest of the row; whether the offer can still be earned,
 * and the net price it is earned at, follow the charge's adjustments in force (a concession lowers the net price, a
 * cancellation or a write-off ends the offer: R31). All three null when there is none: the discount was taken at
 * issue, nothing is left to earn (R43), or the charge is no plan charge from the schedule.
 *
 * `replaces_cancelled` (review I1): true on a plan charge made in place of instalments cancelled in the same step, when
 * a family moves to the yearly plan (MoveToYearlyPlan). Such a charge may cover months a cancelled charge still names.
 *
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property string $enrolment_id
 * @property string $fee_head_id
 * @property ChargeSource $source
 * @property FeeBasis $basis
 * @property CarbonImmutable|null $covers_from a first of month
 * @property CarbonImmutable|null $covers_to a last of month
 * @property int|null $months
 * @property string|null $fee_plan_instalment_id
 * @property string|null $fee_schedule_line_id
 * @property Money|null $unit_amount
 * @property Money $amount
 * @property CarbonImmutable $issued_on
 * @property CarbonImmutable $due_on
 * @property string $description
 * @property string|null $origin_type
 * @property string|null $origin_id
 * @property Money|null $plan_discount_amount
 * @property string|null $plan_discount_rate
 * @property CarbonImmutable|null $plan_discount_by
 * @property bool $replaces_cancelled made in place of charges cancelled in the same step (MoveToYearlyPlan)
 * @property-read FeeHead $head
 * @property-read Enrolment $enrolment
 * @property-read Student $student
 * @property-read FeeScheduleLine|null $scheduleLine
 */
#[Fillable(['student_id', 'enrolment_id', 'fee_head_id', 'source', 'basis', 'covers_from', 'covers_to', 'months', 'fee_plan_instalment_id', 'fee_schedule_line_id', 'unit_amount', 'amount', 'issued_on', 'due_on', 'description', 'origin_type', 'origin_id', 'plan_discount_amount', 'plan_discount_rate', 'plan_discount_by', 'replaces_cancelled'])]
#[Classified(DataClass::Fact)]
#[UseFactory(FeeChargeFactory::class)]
class FeeCharge extends Model
{
    /** @use HasFactory<FeeChargeFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'fee_charges';

    /**
     * The charge another module raised for its origin (ChargeCreator): `source = module` and the origin, the key of
     * the partial unique index `fee_charges_module_origin_once`.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function ofOrigin(Builder $query, string $type, string $id): void
    {
        $query->where('source', ChargeSource::Module)->where('origin_type', $type)->where('origin_id', $id);
    }

    /**
     * Charges from the schedule, of an enrolment not void, whose price does not fit their enrolment's class now: priced
     * from a line for another class (after ChangeClass, O9), or corrected (CorrectClassPrice) for a class it is no longer
     * in (re-review N8: moved on, or back). The class corrections of the Needs attention worklist (C11), and what
     * AcceptClassPrice and CorrectClassPrice refuse anything else as. A correction stands unless its request was
     * rejected.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function pricedForAnotherClass(Builder $query): void
    {
        $query->where('fee_charges.source', ChargeSource::Schedule)
            ->whereExists(fn (QueryBuilder $enrolment) => $enrolment->selectRaw('1')->from('enrolments')
                ->whereColumn('enrolments.id', 'fee_charges.enrolment_id')
                ->where('enrolments.status', '<>', EnrolmentStatus::Void->value)
                ->where(fn (QueryBuilder $other) => $other
                    ->whereExists(fn (QueryBuilder $line) => $line->selectRaw('1')->from('fee_schedule_lines')
                        ->whereColumn('fee_schedule_lines.id', 'fee_charges.fee_schedule_line_id')
                        ->whereNotNull('fee_schedule_lines.class_id')
                        ->whereColumn('fee_schedule_lines.class_id', '<>', 'enrolments.class_id'))
                    ->orWhereExists(fn (QueryBuilder $corrected) => $corrected->selectRaw('1')->from('fee_class_acceptances')
                        ->whereColumn('fee_class_acceptances.fee_charge_id', 'fee_charges.id')
                        ->where('fee_class_acceptances.corrected', true)
                        ->whereColumn('fee_class_acceptances.class_id', '<>', 'enrolments.class_id')
                        ->whereNotExists(fn (QueryBuilder $rejected) => $rejected->selectRaw('1')->from('fee_adjustment_requests')
                            ->whereColumn('fee_adjustment_requests.id', 'fee_class_acceptances.fee_adjustment_request_id')
                            ->where('fee_adjustment_requests.status', 'rejected')))));
    }

    /** @return BelongsTo<FeeScheduleLine, $this> */
    public function scheduleLine(): BelongsTo
    {
        return $this->belongsTo(FeeScheduleLine::class, 'fee_schedule_line_id');
    }

    /** @return BelongsTo<FeeHead, $this> */
    public function head(): BelongsTo
    {
        return $this->belongsTo(FeeHead::class, 'fee_head_id');
    }

    /** @return BelongsTo<Enrolment, $this> */
    public function enrolment(): BelongsTo
    {
        return $this->belongsTo(Enrolment::class);
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => ChargeSource::class,
            'basis' => FeeBasis::class,
            'covers_from' => 'immutable_date',
            'covers_to' => 'immutable_date',
            'months' => 'integer',
            'unit_amount' => MoneyCast::class,
            'amount' => MoneyCast::class,
            'issued_on' => 'immutable_date',
            'due_on' => 'immutable_date',
            'plan_discount_amount' => MoneyCast::class,
            'plan_discount_rate' => 'decimal:6',
            'plan_discount_by' => 'immutable_date',
            'replaces_cancelled' => 'boolean',
        ];
    }
}
