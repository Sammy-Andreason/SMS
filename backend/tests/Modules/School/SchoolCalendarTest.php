<?php

declare(strict_types=1);

use App\Modules\School\Calendar\SchoolDayCalendar;
use App\Modules\School\ClosureKind;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClosure;
use App\Modules\School\Weekday;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActsInSchool;

afterEach(function (): void {
    ActsInSchool::none();
});

function calDay(string $day): CarbonImmutable
{
    return CarbonImmutable::parse($day);
}

/** A school with the made-up year 2027-03-01 (a Monday) to 2027-12-15 (a Wednesday). */
function calendarSchool(School $school, string $startsOn = '2027-03-01', string $endsOn = '2027-12-15'): School
{
    inSchool($school, fn () => AcademicYear::factory()->create(['starts_on' => $startsOn, 'ends_on' => $endsOn]));

    return $school;
}

function closureIn(School $school, string $first, string $last, ClosureKind $kind = ClosureKind::Holiday, string $name = 'Closed'): SchoolClosure
{
    return inSchool($school, fn (): SchoolClosure => SchoolClosure::factory()->create(['name' => $name, 'kind' => $kind, 'first_day' => $first, 'last_day' => $last]));
}

/**
 * @param  list<CarbonImmutable>  $days
 * @return list<string>
 */
function calDays(array $days): array
{
    return array_map(fn (CarbonImmutable $day): string => $day->toDateString(), $days);
}

it('names the weekday of a date', function (): void {
    expect(Weekday::of(calDay('2027-03-01')))->toBe(Weekday::Mon)
        ->and(Weekday::of(calDay('2027-03-06')))->toBe(Weekday::Sat)
        ->and(Weekday::of(calDay('2027-03-07')))->toBe(Weekday::Sun)
        ->and(array_column(Weekday::cases(), 'value'))->toBe(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'])
        ->and(array_column(ClosureKind::cases(), 'value'))->toBe(['holiday', 'break']);
});

it('counts Monday to Friday by default and skips weekends', function (): void {
    [$a] = twoSchools();
    calendarSchool($a);

    inSchool($a, function (): void {
        $calendar = app(SchoolCalendar::class);

        expect($calendar->isSchoolDay(calDay('2027-03-01')))->toBeTrue()
            ->and($calendar->isSchoolDay(calDay('2027-03-05')))->toBeTrue()
            ->and($calendar->isSchoolDay(calDay('2027-03-06')))->toBeFalse()
            ->and($calendar->isSchoolDay(calDay('2027-03-07')))->toBeFalse()
            // A time of day changes nothing.
            ->and($calendar->isSchoolDay(CarbonImmutable::parse('2027-03-05 23:30:00')))->toBeTrue()
            ->and($calendar->countSchoolDays(calDay('2027-03-01'), calDay('2027-03-14')))->toBe(10)
            ->and($calendar->countSchoolDays(calDay('2027-03-05'), calDay('2027-03-05')))->toBe(1)
            ->and($calendar->countSchoolDays(calDay('2027-03-06'), calDay('2027-03-06')))->toBe(0)
            ->and($calendar->countSchoolDays(calDay('2027-03-05'), calDay('2027-03-04')))->toBe(0)
            ->and(calDays($calendar->schoolDaysBetween(calDay('2027-03-04'), calDay('2027-03-09'))))->toBe(['2027-03-04', '2027-03-05', '2027-03-08', '2027-03-09'])
            ->and($calendar->schoolDaysBetween(calDay('2027-03-09'), calDay('2027-03-08')))->toBe([]);
    });
});

it('skips a holiday and every day of a break, inclusive of both ends', function (): void {
    [$a] = twoSchools();
    calendarSchool($a);
    closureIn($a, '2027-03-10', '2027-03-10');
    closureIn($a, '2027-03-16', '2027-03-18', ClosureKind::Break, 'Mid-term break');

    inSchool($a, function (): void {
        $calendar = app(SchoolCalendar::class);

        expect($calendar->isSchoolDay(calDay('2027-03-09')))->toBeTrue()
            ->and($calendar->isSchoolDay(calDay('2027-03-10')))->toBeFalse()
            ->and($calendar->isSchoolDay(calDay('2027-03-11')))->toBeTrue()
            ->and($calendar->isSchoolDay(calDay('2027-03-15')))->toBeTrue()
            ->and($calendar->isSchoolDay(calDay('2027-03-16')))->toBeFalse()
            ->and($calendar->isSchoolDay(calDay('2027-03-17')))->toBeFalse()
            ->and($calendar->isSchoolDay(calDay('2027-03-18')))->toBeFalse()
            ->and($calendar->isSchoolDay(calDay('2027-03-19')))->toBeTrue()
            // 15 weekdays from 8 to 26 March, less the holiday and the three days of the break.
            ->and($calendar->countSchoolDays(calDay('2027-03-08'), calDay('2027-03-26')))->toBe(11)
            ->and(calDays($calendar->schoolDaysBetween(calDay('2027-03-15'), calDay('2027-03-19'))))->toBe(['2027-03-15', '2027-03-19']);
    });
});

it('follows a changed weekdays setting (Monday to Saturday)', function (): void {
    [$a] = twoSchools();
    calendarSchool($a);
    ActsInSchool::setupAdmin($a);
    app(SaveSetting::class)->handle('school.weekdays', ['mon', 'tue', 'wed', 'thu', 'fri', 'sat']);

    $calendar = app(SchoolCalendar::class);
    expect($calendar->isSchoolDay(calDay('2027-03-06')))->toBeTrue()
        ->and($calendar->isSchoolDay(calDay('2027-03-07')))->toBeFalse()
        ->and($calendar->countSchoolDays(calDay('2027-03-01'), calDay('2027-03-14')))->toBe(12);

    // Only Wednesdays.
    app(SaveSetting::class)->handle('school.weekdays', ['wed']);
    expect(calDays(app(SchoolCalendar::class)->schoolDaysBetween(calDay('2027-03-01'), calDay('2027-03-14'))))->toBe(['2027-03-03', '2027-03-10']);
});

it('is not a school day outside every academic year', function (): void {
    [$a, $b] = twoSchools();
    calendarSchool($a);

    inSchool($a, function (): void {
        $calendar = app(SchoolCalendar::class);

        expect($calendar->isSchoolDay(calDay('2027-02-26')))->toBeFalse()
            ->and($calendar->isSchoolDay(calDay('2027-03-01')))->toBeTrue()
            ->and($calendar->isSchoolDay(calDay('2027-12-15')))->toBeTrue()
            ->and($calendar->isSchoolDay(calDay('2027-12-16')))->toBeFalse()
            ->and($calendar->countSchoolDays(calDay('2027-02-22'), calDay('2027-03-02')))->toBe(2);
    });

    // A school with no year has no school day at all.
    inSchool($b, fn () => expect(app(SchoolCalendar::class)->isSchoolDay(calDay('2027-03-01')))->toBeFalse()
        ->and(app(SchoolCalendar::class)->previousSchoolDay(calDay('2027-03-02')))->toBeNull());
});

it('counts school days across two academic years with a gap between them', function (): void {
    [$a] = twoSchools();
    calendarSchool($a, '2027-03-01', '2027-07-02');
    calendarSchool($a, '2027-07-19', '2027-12-15');

    inSchool($a, function (): void {
        $calendar = app(SchoolCalendar::class);

        // 28 Jun to 23 Jul: the first year's last week (5), the gap (10 weekdays, none), the second year's first week (5).
        expect($calendar->countSchoolDays(calDay('2027-06-28'), calDay('2027-07-23')))->toBe(10)
            ->and($calendar->isSchoolDay(calDay('2027-07-02')))->toBeTrue()
            ->and($calendar->isSchoolDay(calDay('2027-07-05')))->toBeFalse()
            ->and($calendar->isSchoolDay(calDay('2027-07-16')))->toBeFalse()
            ->and($calendar->isSchoolDay(calDay('2027-07-19')))->toBeTrue()
            ->and($calendar->previousSchoolDay(calDay('2027-07-19'))?->toDateString())->toBe('2027-07-02');
    });
});

it('finds the previous school day over a weekend and a holiday', function (): void {
    [$a] = twoSchools();
    calendarSchool($a);
    closureIn($a, '2027-03-12', '2027-03-12');

    inSchool($a, function (): void {
        $calendar = app(SchoolCalendar::class);

        // Monday after a Friday holiday: Thursday.
        expect($calendar->previousSchoolDay(calDay('2027-03-15'))?->toDateString())->toBe('2027-03-11')
            // Strictly before: a school day's previous is the day before it.
            ->and($calendar->previousSchoolDay(calDay('2027-03-11'))?->toDateString())->toBe('2027-03-10')
            ->and($calendar->previousSchoolDay(calDay('2027-03-01')))->toBeNull()
            // The year's last day is 366 days before 15 December 2028, so it is still found; a day later it is not.
            ->and($calendar->previousSchoolDay(calDay('2028-12-15'))?->toDateString())->toBe('2027-12-15')
            ->and($calendar->previousSchoolDay(calDay('2028-12-16')))->toBeNull();
    });
});

it('counts schoolDaysAgo for the review window', function (): void {
    [$a] = twoSchools();
    calendarSchool($a);

    inSchool($a, function (): void {
        $calendar = app(SchoolCalendar::class);

        // Friday to next Wednesday: Monday, Tuesday, Wednesday.
        expect($calendar->schoolDaysAgo(calDay('2027-03-05'), calDay('2027-03-10')))->toBe(3)
            ->and($calendar->schoolDaysAgo(calDay('2027-03-05'), calDay('2027-03-05')))->toBe(0)
            ->and($calendar->schoolDaysAgo(calDay('2027-03-05'), calDay('2027-03-07')))->toBe(0)
            ->and($calendar->schoolDaysAgo(calDay('2027-03-05'), calDay('2027-03-08')))->toBe(1)
            ->and($calendar->schoolDaysAgo(calDay('2027-03-10'), calDay('2027-03-05')))->toBe(0);
    });
});

it('stops a day counting once a closure covering it is added', function (): void {
    [$a] = twoSchools();
    calendarSchool($a);

    inSchool($a, fn () => expect(app(SchoolCalendar::class)->countSchoolDays(calDay('2027-03-01'), calDay('2027-03-05')))->toBe(5));

    closureIn($a, '2027-03-02', '2027-03-03', ClosureKind::Break);

    inSchool($a, fn () => expect(app(SchoolCalendar::class)->countSchoolDays(calDay('2027-03-01'), calDay('2027-03-05')))->toBe(3)
        ->and(app(SchoolCalendar::class)->isSchoolDay(calDay('2027-03-02')))->toBeFalse());
});

it('keeps each school apart', function (): void {
    [$a, $b] = twoSchools();
    calendarSchool($a);
    calendarSchool($b);
    closureIn($a, '2027-03-10', '2027-03-10');

    expect(inSchool($a, fn (): bool => app(SchoolCalendar::class)->isSchoolDay(calDay('2027-03-10'))))->toBeFalse()
        ->and(inSchool($b, fn (): bool => app(SchoolCalendar::class)->isSchoolDay(calDay('2027-03-10'))))->toBeTrue();

    // One instance kept by mistake across schools still answers for the school current at each call.
    $calendar = inSchool($a, fn (): SchoolCalendar => app(SchoolCalendar::class));
    expect(inSchool($a, fn (): bool => $calendar->isSchoolDay(calDay('2027-03-10'))))->toBeFalse()
        ->and(inSchool($b, fn (): bool => $calendar->isSchoolDay(calDay('2027-03-10'))))->toBeTrue()
        ->and(inSchool($a, fn (): bool => $calendar->isSchoolDay(calDay('2027-03-10'))))->toBeFalse();
});

it('resolves the SchoolCalendar contract to SchoolDayCalendar, a fresh instance each time', function (): void {
    $first = app(SchoolCalendar::class);

    expect($first)->toBeInstanceOf(SchoolDayCalendar::class)
        ->and(app(SchoolCalendar::class))->not->toBe($first);
});

it('lists the closures that touch a range, earliest first', function (): void {
    [$a, $b] = twoSchools();
    calendarSchool($a);
    $break = closureIn($a, '2027-03-16', '2027-03-18', ClosureKind::Break);
    $holiday = closureIn($a, '2027-03-10', '2027-03-10');
    closureIn($b, '2027-03-16', '2027-03-16');

    inSchool($a, function () use ($break, $holiday): void {
        $calendar = app(SchoolDayCalendar::class);
        $ids = fn (string $from, string $to): array => $calendar->closuresBetween(calDay($from), calDay($to))->pluck('id')->all();

        expect($ids('2027-03-01', '2027-03-31'))->toBe([$holiday->id, $break->id])
            ->and($ids('2027-03-18', '2027-03-20'))->toBe([$break->id])
            ->and($ids('2027-03-19', '2027-03-20'))->toBe([])
            ->and($ids('2027-03-11', '2027-03-16'))->toBe([$break->id])
            ->and($ids('2027-03-11', '2027-03-15'))->toBe([])
            ->and($ids('2027-03-10', '2027-03-10'))->toBe([$holiday->id]);
    });
});

it('reads the weekdays, the years and the closures once per instance and school, however many days it is asked', function (): void {
    [$a] = twoSchools();
    calendarSchool($a);
    closureIn($a, '2027-03-10', '2027-03-10');
    $calendar = inSchool($a, fn (): SchoolCalendar => app(SchoolCalendar::class));

    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        if (preg_match('/academic_years|school_closures|settings/', $query->sql) === 1) {
            $queries++;
        }
    });

    inSchool($a, fn () => expect($calendar->countSchoolDays(calDay('2027-03-01'), calDay('2027-03-31')))->toBe(22)
        ->and($calendar->isSchoolDay(calDay('2027-03-10')))->toBeFalse());
    expect($queries)->toBeGreaterThan(0)->toBeLessThanOrEqual(3);

    // A closure added since is not seen by this instance; the next resolve sees it.
    closureIn($a, '2027-03-11', '2027-03-11');
    expect(inSchool($a, fn (): bool => $calendar->isSchoolDay(calDay('2027-03-11'))))->toBeTrue()
        ->and(inSchool($a, fn (): bool => app(SchoolCalendar::class)->isSchoolDay(calDay('2027-03-11'))))->toBeFalse();
});
