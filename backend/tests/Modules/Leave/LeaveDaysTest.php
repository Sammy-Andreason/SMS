<?php

declare(strict_types=1);

use App\Modules\Leave\LeaveCounting;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Support\LeaveDays;
use App\Modules\Leave\Support\WorkingDays;
use App\Modules\People\Models\Staff;
use App\Modules\School\ClosureKind;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClosure;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Tests\Support\ActsInSchool;

afterEach(function (): void {
    ActsInSchool::none();
});

/** $school with the year 2027-03-01 (a Monday) to 2027-12-15 and a holiday on Wednesday 10 March. */
function leaveDaysSchool(School $school): School
{
    inSchool($school, function (): void {
        AcademicYear::factory()->create(['starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
        SchoolClosure::factory()->create(['name' => 'Holiday', 'kind' => ClosureKind::Holiday, 'first_day' => '2027-03-10', 'last_day' => '2027-03-10']);
    });

    return $school;
}

/** Counted for someone who does not work during student breaks: their working days are the school days. */
function leaveDaysOf(LeaveCounting $counting, string $first, string $last, bool $halfDay = false): float
{
    $staff = Staff::factory()->create(['works_during_breaks' => false]);

    return LeaveDays::count(LeaveType::factory()->make(['counting' => $counting]), CarbonImmutable::parse($first), CarbonImmutable::parse($last), $halfDay, app(WorkingDays::class), $staff->id);
}

it('prorates to the nearest half day: 10 days for 6 months is 5, for 1 month is 1, 12 days for 5 months is 5', function (float $yearly, int $months, float $days): void {
    expect(LeaveDays::proRata($yearly, $months))->toBe($days);
})->with([
    '10 days, 6 months' => [10.0, 6, 5.0],
    '10 days, 1 month' => [10.0, 1, 1.0],
    '12 days, 5 months' => [12.0, 5, 5.0],
    '10 days, 12 months' => [10.0, 12, 10.0],
    '10 days, 0 months' => [10.0, 0, 0.0],
    '10 days, 7 months: 5.83 is 6' => [10.0, 7, 6.0],
    '3 days, 1 month: 0.25 rounds half up to 0.5' => [3.0, 1, 0.5],
    '9 days, 1 month: 0.75 rounds half up to 1' => [9.0, 1, 1.0],
    '1.5 days, 1 month: 0.125 is 0' => [1.5, 1, 0.0],
    '12.5 days, 6 months: 6.25 rounds half up to 6.5' => [12.5, 6, 6.5],
    '180 days, 7 months' => [180.0, 7, 105.0],
]);

it('counts school days for school-day types, skipping weekends and closures', function (): void {
    [$a] = twoSchools();
    leaveDaysSchool($a);

    inSchool($a, function (): void {
        // Monday 1 March to Friday 12 March: ten weekdays, less the holiday on the 10th.
        expect(leaveDaysOf(LeaveCounting::SchoolDays, '2027-03-01', '2027-03-12'))->toBe(9.0)
            ->and(leaveDaysOf(LeaveCounting::SchoolDays, '2027-03-01', '2027-03-05'))->toBe(5.0)
            ->and(leaveDaysOf(LeaveCounting::SchoolDays, '2027-03-06', '2027-03-07'))->toBe(0.0)
            ->and(leaveDaysOf(LeaveCounting::SchoolDays, '2027-03-10', '2027-03-10'))->toBe(0.0);
    });
});

it('counts every day from first to last for calendar-day types', function (): void {
    [$a] = twoSchools();
    leaveDaysSchool($a);

    inSchool($a, function (): void {
        expect(leaveDaysOf(LeaveCounting::CalendarDays, '2027-03-01', '2027-03-14'))->toBe(14.0)
            ->and(leaveDaysOf(LeaveCounting::CalendarDays, '2027-03-06', '2027-03-06'))->toBe(1.0)
            // Outside any academic year too: a calendar day is a calendar day.
            ->and(leaveDaysOf(LeaveCounting::CalendarDays, '2027-12-20', '2028-01-10'))->toBe(22.0)
            ->and(leaveDaysOf(LeaveCounting::CalendarDays, '2027-01-01', '2027-06-29'))->toBe(180.0);
    });
});

it('counts a half day as 0.5', function (): void {
    [$a] = twoSchools();
    leaveDaysSchool($a);

    inSchool($a, function (): void {
        expect(leaveDaysOf(LeaveCounting::SchoolDays, '2027-03-02', '2027-03-02', halfDay: true))->toBe(0.5)
            ->and(leaveDaysOf(LeaveCounting::CalendarDays, '2027-03-02', '2027-03-02', halfDay: true))->toBe(0.5)
            ->and(leaveDaysOf(LeaveCounting::SchoolDays, '2027-03-02', '2027-03-02'))->toBe(1.0);
    });
});

it('shows days without a trailing .0', function (): void {
    expect(LeaveDays::label(0.5))->toBe('half a day')
        ->and(LeaveDays::label(1.0))->toBe('1 day')
        ->and(LeaveDays::label(10.0))->toBe('10 days')
        ->and(LeaveDays::label(2.5))->toBe('2.5 days')
        ->and(LeaveDays::label(0.0))->toBe('0 days')
        ->and(LeaveDays::label(1.5))->toBe('1.5 days');
});
