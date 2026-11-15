<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Fees\Actions\CreateFeeCalendar;
use App\Modules\Fees\Actions\EnsureFeeEnrolment;
use App\Modules\Fees\Actions\SwitchFeesOn;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;

/**
 * The fee enrolment tests' fixtures (FeeEnrolmentTest, FeeSetupScreenTest, StudentFeesPageTest). Needs a test clock
 * in November 2026.
 */
final class FeeEnrolments
{
    /**
     * FeeCalendars::year() (fees started from November 2026, the accountant signed in) with section V-A of the 2026
     * year and, unless $calendar is false, the year's default fee calendar (March 2026 to February 2027).
     *
     * @return array{school: School, year: AcademicYear, accountant: User, section: Section}
     */
    public static function school(bool $calendar = true, string $startMonth = '2026-11-01'): array
    {
        $setup = FeeCalendars::year();
        if ($startMonth !== '2026-11-01') {
            app(SwitchFeesOn::class)->handle(CarbonImmutable::parse($startMonth));
        }
        if ($calendar) {
            app(CreateFeeCalendar::class)->handle($setup['year'], null);
        }
        $section = sectionIn($setup['year'], SchoolClass::query()->where('name', 'V')->sole(), 'A');

        return [...$setup, 'section' => $section];
    }

    /** A new student "$first Dorji", enrolled in $section from $joinedOn. */
    public static function enrol(Section $section, string $first = 'Pema', string $joinedOn = '2026-03-01'): Enrolment
    {
        $student = Student::factory()->create(['first_name' => $first, 'last_name' => 'Dorji']);

        return app(EnrolStudent::class)->handle($student, $section, CarbonImmutable::parse($joinedOn));
    }

    public static function ensure(Enrolment $enrolment): FeeEnrolment
    {
        return app(EnsureFeeEnrolment::class)->handle($enrolment);
    }

    /** @return array{string, string, string} billing_from, billing_to, period_kind */
    public static function period(FeeEnrolment $fe): array
    {
        $fe->refresh();

        return [$fe->billing_from->toDateString(), $fe->billing_to->toDateString(), $fe->period_kind->value];
    }

    /** @return list<array{string, string}> the plan rows as [effective_from, plan], in month order */
    public static function plans(FeeEnrolment $fe): array
    {
        return array_values($fe->plans()->orderBy('effective_from')->get()
            ->map(fn ($row): array => [$row->effective_from->toDateString(), $row->plan->value])->all());
    }
}
