<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeeScheduleLine;
use App\Modules\Fees\Models\FeeSchedulePlanTerm;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\ScheduleStatus;
use App\Modules\Fees\Support\FeesTemplate;
use App\Modules\Fees\Support\FeeYear;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;

/**
 * The draft of $year's fee schedule (design 3.3), to edit and publish: the year's draft when it has one (a year has
 * at most one), else a new one copied from the school's latest published version (this year's, or failing that the
 * last of an earlier year), else from the template's defaults (Templates/school_standard.php: tuition Nu. 14,000 a
 * month for every class, no plan discount; D1, D2), with every plan's term, its rate and its pay-by days (pilot plan F2.1). A line of a head or class no longer
 * live is left out of either. The draft's month is provisional, the year's first fee month, until it is
 * published.
 *
 * Needs fees.setup.manage. The year's row is held FOR UPDATE while the draft is looked for and made, so two starts
 * at once make one draft (the one-draft index is the backstop). Auditable writes `fees.schedule.created` and each
 * line's and term's `.created`.
 */
final readonly class StartScheduleDraft
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(AcademicYear $year): FeeScheduleVersion
    {
        $this->current->require();
        AccessContext::require(FeesPermission::SETUP);

        return Transactions::run(function () use ($year): FeeScheduleVersion {
            AcademicYear::query()->whereKey($year->id)->lockForUpdate()->firstOrFail();

            $draft = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->where('status', ScheduleStatus::Draft)->first();
            if ($draft !== null) {
                return $draft;
            }

            $draft = FeeScheduleVersion::query()->create([
                'academic_year_id' => $year->id,
                'effective_from' => FeeYear::firstMonth($year)->toDateString(),
                'status' => ScheduleStatus::Draft,
            ]);

            [$lines, $rates, $payBy] = $this->source($year);
            foreach ($lines as $line) {
                FeeScheduleLine::query()->create(['fee_schedule_version_id' => $draft->id, ...$line]);
            }
            foreach (FeePlan::cases() as $plan) {
                FeeSchedulePlanTerm::query()->create(['fee_schedule_version_id' => $draft->id, 'plan' => $plan, 'discount_rate' => $rates[$plan->value] ?? '0', 'pay_by_days' => $payBy[$plan->value] ?? null]);
            }

            return $draft;
        });
    }

    /**
     * The lines, rates and pay-by days (pilot plan F2.1) to start from: the latest published version on or before $year's, else the template's.
     * Either way only what can still be priced: a line of a head archived (or now ad hoc) or of a class archived since
     * is left out, so the draft saves as it starts.
     *
     * @return array{list<array{fee_head_id: string, class_id: string|null, amount: Money}>, array<string, string>, array<string, int|null>}
     */
    private function source(AcademicYear $year): array
    {
        $heads = [];
        foreach (FeeHead::query()->live()->where('basis', '<>', FeeBasis::AdHoc)->get() as $head) {
            $heads[$head->code] = $head->id;
        }
        $classes = SchoolClass::query()->active()->pluck('id')->all();

        $latest = FeeScheduleVersion::query()
            ->join('academic_years', 'academic_years.id', '=', 'fee_schedule_versions.academic_year_id')
            ->where('fee_schedule_versions.status', ScheduleStatus::Published)
            ->where('academic_years.starts_on', '<=', $year->starts_on->toDateString())
            ->orderByDesc('academic_years.starts_on')
            ->orderByDesc('fee_schedule_versions.effective_from')
            ->select('fee_schedule_versions.*')
            ->with(['lines', 'terms'])
            ->first();

        if ($latest !== null) {
            $lines = [];
            foreach ($latest->priceLines() as $line) {
                if (in_array($line['head_id'], $heads, true) && ($line['class_id'] === null || in_array($line['class_id'], $classes, true))) {
                    $lines[] = ['fee_head_id' => $line['head_id'], 'class_id' => $line['class_id'], 'amount' => $line['amount']];
                }
            }

            return [$lines, $latest->rates(), $latest->payBy()];
        }

        $template = FeesTemplate::rows()['schedule'];
        $lines = [];
        foreach ($template['lines'] as $line) {
            if (isset($heads[$line['head']])) {
                // Every template line is for every class (D1): a school's classes are its own.
                $lines[] = ['fee_head_id' => $heads[$line['head']], 'class_id' => null, 'amount' => Money::chhetrum($line['amount'])];
            }
        }

        return [$lines, $template['plan_terms'], []];
    }
}
