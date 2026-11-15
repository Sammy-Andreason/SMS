<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Support\FeeEnrolmentView;
use App\Modules\Fees\Support\FeesStartState;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Platform\Settings\Settings;

/**
 * Fee setup by class (design 7.1): a section's students, each with their fee side (Support\FeeEnrolmentView), in
 * name order. A section's students are the enrolments, not void, whose latest placement is in it (a student moved
 * to another section is listed there; one who left stays where they were). A student with no fee enrolment yet is
 * shown on the defaults, and none is made to show them.
 */
final class FeeSetupRows
{
    /**
     * @return list<array{enrolment: Enrolment, fees: FeeEnrolmentView}>
     */
    public static function forSection(Section $section): array
    {
        $enrolments = Enrolment::query()
            ->where('academic_year_id', $section->academic_year_id)
            ->where('status', '!=', EnrolmentStatus::Void)
            ->whereHas('placements', fn ($placement) => $placement->where('section_id', $section->id))
            ->with(['student', 'placements'])
            ->get()
            ->filter(fn (Enrolment $enrolment): bool => $enrolment->placements
                ->sortBy(fn (EnrolmentPlacement $placement): string => $placement->starts_on->toDateString())
                ->last()?->section_id === $section->id);

        return self::rows($enrolments->all(), AcademicYear::query()->findOrFail($section->academic_year_id));
    }

    /**
     * Each of $enrolments (all of $year) with its fee side, in the students' name order.
     *
     * @param  array<array-key, Enrolment>  $enrolments
     * @return list<array{enrolment: Enrolment, fees: FeeEnrolmentView}>
     */
    public static function rows(array $enrolments, AcademicYear $year): array
    {
        $feeEnrolments = FeeEnrolment::query()->whereIn('enrolment_id', array_map(fn (Enrolment $enrolment): string => $enrolment->id, $enrolments))
            ->with(['plans', 'heads.head'])->get()->keyBy('enrolment_id');
        $settings = app(Settings::class);
        $feeMonths = FeeMonths::forYear($year);
        $start = $settings->dateOrNull(FeesStartState::START_MONTH);
        $defaultPlan = FeePlan::from($settings->string('fees.default_plan'));

        $rows = [];
        foreach ($enrolments as $enrolment) {
            $fe = $feeEnrolments->get($enrolment->id);
            $rows[] = [
                'enrolment' => $enrolment,
                'fees' => $fe instanceof FeeEnrolment ? FeeEnrolmentView::of($fe) : FeeEnrolmentView::defaults($enrolment, $feeMonths, $start, $defaultPlan),
            ];
        }
        usort($rows, fn (array $a, array $b): int => [$a['enrolment']->student->first_name, $a['enrolment']->student->last_name, $a['enrolment']->id]
            <=> [$b['enrolment']->student->first_name, $b['enrolment']->student->last_name, $b['enrolment']->id]);

        return $rows;
    }
}
