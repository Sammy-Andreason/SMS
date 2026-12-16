<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\CreateFeeCalendar;
use App\Modules\Fees\Actions\RecreateFeeCalendar;
use App\Modules\Fees\Actions\SaveInstalment;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Queries\FeeMonths;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCalendars;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * The year's rows of $plan as [covers_from, covers_to, issue_on, due_on], in seq order.
 *
 * @return list<array{string, string, string, string}>
 */
function calendarRows(AcademicYear $year, FeePlan $plan): array
{
    return array_values(FeePlanInstalment::query()->where('academic_year_id', $year->id)->where('plan', $plan)->orderBy('seq')->get()
        ->map(fn (FeePlanInstalment $row): array => [$row->covers_from->toDateString(), $row->covers_to->toDateString(), $row->issue_on->toDateString(), $row->due_on->toDateString()])
        ->all());
}

it('creates 12, 4, 2 and 1 instalments covering the same twelve months', function (): void {
    $year = FeeCalendars::year()['year'];
    app(CreateFeeCalendar::class)->handle($year, null);

    $monthly = calendarRows($year, FeePlan::Monthly);
    expect($monthly)->toHaveCount(12)
        ->and($monthly[0])->toBe(['2026-03-01', '2026-03-31', '2026-03-01', '2026-03-10'])
        ->and($monthly[11])->toBe(['2027-02-01', '2027-02-28', '2027-02-01', '2027-02-10'])
        ->and(array_column(calendarRows($year, FeePlan::Quarterly), 0))->toBe(['2026-03-01', '2026-06-01', '2026-09-01', '2026-12-01'])
        ->and(calendarRows($year, FeePlan::HalfYearly))->toBe([
            ['2026-03-01', '2026-08-31', '2026-03-01', '2026-03-10'],
            ['2026-09-01', '2027-02-28', '2026-09-01', '2026-09-10'],
        ])
        ->and(calendarRows($year, FeePlan::Annual))->toBe([['2026-03-01', '2027-02-28', '2026-03-01', '2026-03-10']]);

    // Each monthly row is one whole month, the next straight after the last; every plan covers March to February.
    foreach ($monthly as $i => [$from, $to]) {
        expect(CarbonImmutable::parse($from)->endOfMonth()->toDateString())->toBe($to);
        if ($i > 0) {
            expect(CarbonImmutable::parse($monthly[$i - 1][1])->addDay()->toDateString())->toBe($from);
        }
    }
    expect(FeeMonths::forYear($year))->toHaveCount(12)
        ->and(FeeMonths::forYear($year)[0]->toDateString())->toBe('2026-03-01')
        ->and(FeeMonths::forYear($year)[11]->toDateString())->toBe('2027-02-01');

    // Audited row by row, and refused a second time, adding nothing.
    expect(AuditEvent::query()->where('action', 'fees.instalment.created')->count())->toBe(19);
    expect(fn () => app(CreateFeeCalendar::class)->handle($year, null))->toThrow(FieldError::class, 'fees.calendar.exists');
    expect(FeePlanInstalment::query()->count())->toBe(19);
});

it('instalments of a plan cannot overlap', function (): void {
    $year = FeeCalendars::year()['year'];
    app(CreateFeeCalendar::class)->handle($year, null);

    // A thirteenth monthly row over April, as the app's own role: the exclusion constraint refuses it.
    expect(fn () => FeePlanInstalment::factory()->create([
        'academic_year_id' => $year->id, 'plan' => FeePlan::Monthly, 'seq' => 13,
        'covers_from' => '2026-04-01', 'covers_to' => '2026-04-30', 'issue_on' => '2026-04-01', 'due_on' => '2026-04-10',
    ]))->toThrow(QueryException::class, 'fee_plan_instalments_no_overlap');

    // Another plan may cover the same months; the checks hold the shape of every row.
    $bad = [
        ['covers_from' => '2026-04-02', 'covers_to' => '2026-04-30'],
        ['covers_from' => '2026-04-01', 'covers_to' => '2026-04-29'],
        ['covers_from' => '2026-04-01', 'covers_to' => '2026-04-30', 'issue_on' => '2026-04-11', 'due_on' => '2026-04-10'],
    ];
    foreach ($bad as $attributes) {
        expect(fn () => FeePlanInstalment::factory()->create(['academic_year_id' => $year->id, 'plan' => FeePlan::Monthly, 'seq' => 13, 'issue_on' => '2026-04-01', 'due_on' => '2026-04-10', ...$attributes]))
            ->toThrow(QueryException::class);
    }
    expect(FeePlanInstalment::query()->count())->toBe(19);
});

it('due dates fall on the 10th of months 1 and 7 for half-yearly', function (): void {
    $year = FeeCalendars::year()['year'];
    app(CreateFeeCalendar::class)->handle($year, null);

    expect(array_column(calendarRows($year, FeePlan::HalfYearly), 3))->toBe(['2026-03-10', '2026-09-10'])
        ->and(array_column(calendarRows($year, FeePlan::Annual), 3))->toBe(['2026-03-10']);
});

it('starts the fee months at the academic year\'s first month', function (): void {
    // A year from 14 January 2027 to the end of November: the fee months are January to December, whatever its last
    // day; a leap February has its 29th.
    $year = FeeCalendars::year('2027-01-14', '2027-11-30')['year'];
    app(CreateFeeCalendar::class)->handle($year, null);

    $monthly = calendarRows($year, FeePlan::Monthly);
    expect($monthly[0])->toBe(['2027-01-01', '2027-01-31', '2027-01-01', '2027-01-10'])
        ->and($monthly[11][0])->toBe('2027-12-01')
        ->and(calendarRows($year, FeePlan::Annual))->toBe([['2027-01-01', '2027-12-31', '2027-01-01', '2027-01-10']]);

    [$b] = twoSchools();
    ActsInSchool::none();
    feesBooksOf($b);
    $leap = AcademicYear::factory()->create(['name' => '2027-28', 'starts_on' => '2027-09-01', 'ends_on' => '2028-06-30']);
    app(CreateFeeCalendar::class)->handle($leap, null);
    expect(calendarRows($leap, FeePlan::Monthly)[5])->toBe(['2028-02-01', '2028-02-29', '2028-02-01', '2028-02-10'])
        ->and(calendarRows($leap, FeePlan::HalfYearly)[0][1])->toBe('2028-02-29');
});

it('bills the months after the last issue month with that month when the setting is set', function (): void {
    $year = FeeCalendars::year()['year'];
    // 12: the January and February instalments are billed with December's.
    app(CreateFeeCalendar::class)->handle($year, 12);
    // Saved with the calendar, so a recreate later starts from it.
    expect(app(Settings::class)->intOrNull('fees.calendar.last_issue_month'))->toBe(12);

    $monthly = calendarRows($year, FeePlan::Monthly);
    expect($monthly[9])->toBe(['2026-12-01', '2026-12-31', '2026-12-01', '2026-12-10'])
        ->and($monthly[10])->toBe(['2027-01-01', '2027-01-31', '2026-12-01', '2026-12-10'])
        ->and($monthly[11])->toBe(['2027-02-01', '2027-02-28', '2026-12-01', '2026-12-10'])
        // Every other row is billed in its own month; half-yearly and annual start before December.
        ->and($monthly[8][2])->toBe('2026-11-01')
        ->and(array_column(calendarRows($year, FeePlan::HalfYearly), 2))->toBe(['2026-03-01', '2026-09-01']);

    // The month is a place in the fee year, not a number: 9 (September) moves no half-yearly row (the second starts
    // in September), but every monthly row from October on to September.
    ActsInSchool::none();
    [$b] = twoSchools();
    feesBooksOf($b);
    $other = yearAndClassV()['year'];
    app(CreateFeeCalendar::class)->handle($other, 9);
    $monthly = calendarRows($other, FeePlan::Monthly);
    expect(array_column($monthly, 2))->toBe([
        '2026-03-01', '2026-04-01', '2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01', '2026-09-01',
        '2026-09-01', '2026-09-01', '2026-09-01', '2026-09-01', '2026-09-01',
    ])->and(array_column(calendarRows($other, FeePlan::HalfYearly), 3))->toBe(['2026-03-10', '2026-09-10']);
});

it('refuses a last issue month outside 1 to 12, writing nothing', function (): void {
    $year = FeeCalendars::year()['year'];

    expect(fn () => app(CreateFeeCalendar::class)->handle($year, 13))->toThrow(FieldError::class, 'settings.invalid');
    expect(FeePlanInstalment::query()->count())->toBe(0)
        ->and(app(Settings::class)->intOrNull('fees.calendar.last_issue_month'))->toBeNull();
});

it('lets a row\'s dates come before its months', function (): void {
    $year = FeeCalendars::year()['year'];
    app(CreateFeeCalendar::class)->handle($year, null);
    $january = FeeCalendars::instalmentOf($year, FeePlan::Monthly, 11);

    // January billed ahead, on 20 November, due 5 December: allowed, audited, its months unchanged.
    app(SaveInstalment::class)->handle($january, CarbonImmutable::parse('2026-11-20'), CarbonImmutable::parse('2026-12-05'));
    expect(calendarRows($year, FeePlan::Monthly)[10])->toBe(['2027-01-01', '2027-01-31', '2026-11-20', '2026-12-05'])
        ->and(AuditEvent::query()->where('action', 'fees.instalment.updated')->where('subject_id', $january->id)->count())->toBe(1);

    // Issued after its last month is refused (M2), here and by the database.
    expect(fn () => app(SaveInstalment::class)->handle($january, CarbonImmutable::parse('2027-02-01'), CarbonImmutable::parse('2027-02-10')))
        ->toThrow(FieldError::class, 'fees.calendar.issue_after_months');
    expect(fn () => FeePlanInstalment::factory()->create(['academic_year_id' => $year->id, 'plan' => FeePlan::Monthly, 'seq' => 13,
        'covers_from' => '2027-03-01', 'covers_to' => '2027-03-31', 'issue_on' => '2027-04-01', 'due_on' => '2027-04-10']))
        ->toThrow(QueryException::class, 'issue_within_months');

    // Due before issued is refused, and changes nothing; so is anyone without fees.setup.manage.
    expect(fn () => app(SaveInstalment::class)->handle($january, CarbonImmutable::parse('2026-12-05'), CarbonImmutable::parse('2026-12-04')))
        ->toThrow(FieldError::class, 'fees.calendar.due_before_issue');
    $school = app(CurrentSchool::class)->require();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    expect(fn () => app(SaveInstalment::class)->handle($january, CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-01-10')))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(CreateFeeCalendar::class)->handle($year, null))->toThrow(AuthorizationException::class);
    expect(fn () => app(RecreateFeeCalendar::class)->handle($year, null))->toThrow(AuthorizationException::class);
    expect(calendarRows($year, FeePlan::Monthly)[10])->toBe(['2027-01-01', '2027-01-31', '2026-11-20', '2026-12-05']);
});

it('recreates an unused calendar from the template and the setting', function (): void {
    $year = FeeCalendars::year()['year'];
    expect(fn () => app(RecreateFeeCalendar::class)->handle($year, null))->toThrow(FieldError::class, 'fees.calendar.missing');

    app(CreateFeeCalendar::class)->handle($year, null);
    $ids = FeePlanInstalment::query()->orderBy('id')->pluck('id')->all();
    app(SaveInstalment::class)->handle(FeeCalendars::instalmentOf($year, FeePlan::Monthly, 4), CarbonImmutable::parse('2026-06-02'), CarbonImmutable::parse('2026-06-12'));

    // D3 settled the other way after the calendar was made: recreating bills January and February with December
    // and puts June's hand-moved dates back, in the same nineteen rows.
    $updates = AuditEvent::query()->where('action', 'fees.instalment.updated')->count();
    app(RecreateFeeCalendar::class)->handle($year, 12);

    expect(FeePlanInstalment::query()->orderBy('id')->pluck('id')->all())->toBe($ids)
        ->and(calendarRows($year, FeePlan::Monthly)[3])->toBe(['2026-06-01', '2026-06-30', '2026-06-01', '2026-06-10'])
        ->and(calendarRows($year, FeePlan::Monthly)[11])->toBe(['2027-02-01', '2027-02-28', '2026-12-01', '2026-12-10'])
        // June, January and February changed; nothing else did.
        ->and(AuditEvent::query()->where('action', 'fees.instalment.updated')->count() - $updates)->toBe(3);

    // The year's start moved a month later since: every row moves with it, through no overlap.
    $year->forceFill(['starts_on' => '2026-04-01', 'ends_on' => '2027-01-15'])->save();
    app(RecreateFeeCalendar::class)->handle($year, null);
    expect(app(Settings::class)->intOrNull('fees.calendar.last_issue_month'))->toBeNull();
    expect(calendarRows($year, FeePlan::Monthly)[0])->toBe(['2026-04-01', '2026-04-30', '2026-04-01', '2026-04-10'])
        ->and(calendarRows($year, FeePlan::Monthly)[11][0])->toBe('2027-03-01')
        ->and(calendarRows($year, FeePlan::HalfYearly)[1][0])->toBe('2026-10-01')
        ->and(FeePlanInstalment::query()->count())->toBe(19);
});

it('a used instalment cannot be edited', function (): void {
    ['year' => $year, 'section' => $section] = FeeDues::school();
    FeeDues::generate(FeeEnrolments::enrol($section), '2026-03-01');
    $march = FeeCalendars::instalmentOf($year, FeePlan::Monthly, 1);

    // The Action refuses first, with its own message; the trigger is the backstop for any other writer.
    expect(refusedWith(fn () => app(SaveInstalment::class)->handle($march, CarbonImmutable::parse('2026-03-02'), CarbonImmutable::parse('2026-03-12'))))->toBe('form|fees.calendar.row_used')
        ->and(fn () => DB::transaction(fn () => $march->forceFill(['due_on' => '2026-03-20'])->save()))->toThrow(QueryException::class, 'fee_plan_instalments_used')
        ->and(fn () => DB::transaction(fn () => $march->delete()))->toThrow(QueryException::class, 'fee_plan_instalments_used')
        ->and(calendarRows($year, FeePlan::Monthly)[0])->toBe(['2026-03-01', '2026-03-31', '2026-03-01', '2026-03-10']);
});

it('an unused row of a used calendar can still be moved', function (): void {
    ['year' => $year, 'section' => $section] = FeeDues::school();
    FeeDues::generate(FeeEnrolments::enrol($section), '2026-03-01');

    app(SaveInstalment::class)->handle(FeeCalendars::instalmentOf($year, FeePlan::Monthly, 2), CarbonImmutable::parse('2026-04-02'), CarbonImmutable::parse('2026-04-12'));

    expect(calendarRows($year, FeePlan::Monthly)[1])->toBe(['2026-04-01', '2026-04-30', '2026-04-02', '2026-04-12']);
});

it('a used calendar cannot be recreated', function (): void {
    ['year' => $year, 'section' => $section] = FeeDues::school();
    FeeDues::generate(FeeEnrolments::enrol($section), '2026-03-01');
    $before = calendarRows($year, FeePlan::Monthly);

    expect(refusedWith(fn () => app(RecreateFeeCalendar::class)->handle($year, 12)))->toBe('form|fees.calendar.used')
        ->and(calendarRows($year, FeePlan::Monthly))->toBe($before)
        ->and(app(Settings::class)->intOrNull('fees.calendar.last_issue_month'))->toBeNull();
});

it('takes the settings lock before the year\'s row, as switching fees on does (phase C review M1)', function (): void {
    $year = FeeCalendars::year()['year'];
    $locks = function (Closure $work): array {
        $seen = [];
        DB::listen(function (QueryExecuted $query) use (&$seen): void {
            if (str_contains($query->sql, 'pg_advisory_xact_lock') && is_string($query->bindings[0] ?? null) && str_starts_with($query->bindings[0], 'school_settings:')) {
                $seen[] = 'settings';
            } elseif (preg_match('/from "academic_years".*for update\s*$/s', $query->sql) === 1) {
                $seen[] = 'year';
            }
        });
        $work();

        return array_values(array_unique($seen));
    };

    expect($locks(fn () => app(CreateFeeCalendar::class)->handle($year, 11)))->toBe(['settings', 'year']);
    expect($locks(fn () => app(RecreateFeeCalendar::class)->handle($year, 12)))->toBe(['settings', 'year']);
});
