<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Fees\Actions\SwitchFeesOn;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;

/** The fee calendar tests' fixtures (CalendarTest, CalendarScreenTest). Needs a test clock in November 2026. */
final class FeeCalendars
{
    /**
     * The first of two schools with Books setup complete, its 2026 year (current; 1 March to 15 December unless other
     * dates are given) and class V, and fees switched on by its accountant, who stays signed in; no calendar yet.
     *
     * @return array{school: School, year: AcademicYear, accountant: User}
     */
    public static function year(string $startsOn = '2026-03-01', string $endsOn = '2026-12-15'): array
    {
        [$school] = twoSchools();
        $accountant = feesBooksOf($school);
        $year = yearAndClassV($startsOn, $endsOn)['year'];
        app(SwitchFeesOn::class)->handle(CarbonImmutable::parse('2026-11-01'));

        return ['school' => $school, 'year' => $year, 'accountant' => $accountant];
    }

    public static function instalmentOf(AcademicYear $year, FeePlan $plan, int $seq): FeePlanInstalment
    {
        return FeePlanInstalment::query()->where('academic_year_id', $year->id)->where('plan', $plan)->where('seq', $seq)->sole();
    }
}
