<?php

declare(strict_types=1);

use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\Queries\StaffDayStatuses;
use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\People\Models\Staff;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClosure;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ActsInSchool;
use Tests\Support\LeaveLedgers;

/*
 * A staff member's day status, decided in one place (plan L3, T32), and the app's month. The clock is Wednesday
 * 10 March 2027, 10:00 in Thimphu. In March: present on Monday 1, absent on Tuesday 2 (the office), on leave on
 * Wednesday 3 (an approval), nothing on Thursday 4, a holiday on Friday 5, a weekend, and nothing since.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-03-10 04:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * The school, Karma (a facilitator) and his marked March.
 *
 * @return array{School, User, Staff}
 */
function staffMonthSchool(): array
{
    $school = School::factory()->create();
    $user = ActsInSchool::userWithRole($school, Role::Facilitator, 'karma@example.com');
    $karma = ActsInSchool::staffOf($school, 'karma@example.com');

    inSchool($school, function () use ($karma): void {
        AcademicYear::factory()->current()->create(['name' => '2027', 'starts_on' => '2027-02-15', 'ends_on' => '2027-12-15']);
        SchoolClosure::factory()->create(['name' => 'Losar', 'first_day' => '2027-03-05', 'last_day' => '2027-03-05']);
        StaffAttendanceDay::factory()->checkedIn()->create(['staff_id' => $karma->id, 'date' => '2027-03-01']);
        StaffAttendanceDay::factory()->create(['staff_id' => $karma->id, 'date' => '2027-03-02', 'status' => StaffDayStatus::Absent, 'source' => StaffDaySource::Office]);
        StaffAttendanceDay::factory()->create(['staff_id' => $karma->id, 'date' => '2027-03-03', 'status' => StaffDayStatus::Leave, 'source' => StaffDaySource::LeaveApproval]);
    });

    return [$school, $user, $karma];
}

/** @return TestResponse<JsonResponse> */
function myMonth(School $school, User $user, string $query = ''): TestResponse
{
    Sanctum::actingAs($user);

    return http()->getJson("/api/v1/schools/{$school->id}/staff-attendance/me{$query}");
}

/**
 * The month's days a `me` answer lists.
 *
 * @param  TestResponse<JsonResponse>  $response
 * @return list<array<mixed>>
 */
function staffMonthDays(TestResponse $response): array
{
    $days = $response->json('data.days');

    return is_array($days) ? array_values(array_filter($days, is_array(...))) : throw new LogicException('No days listed.');
}

/**
 * forStaff's days as day => status (null left out unless $all).
 *
 * @return array<string, string|null>
 */
function dayStatuses(string $staffId, string $from, string $to, bool $all = false): array
{
    $days = app(StaffDayStatuses::class)->forStaff($staffId, CarbonImmutable::parse($from), CarbonImmutable::parse($to));
    $statuses = [];
    foreach ($days as $day) {
        if ($all || $day['status'] !== null) {
            $statuses[$day['day']->toDateString()] = $day['status'];
        }
    }

    return $statuses;
}

it('lists a month: present, absent, leave and not marked on school days, nothing on weekends or after today', function (): void {
    [$school, $user, $karma] = staffMonthSchool();

    $month = myMonth($school, $user, '?month=2027-03')->assertOk();
    $days = staffMonthDays($month);
    expect($days)->toHaveCount(31)
        ->and(array_slice($days, 0, 11))->toBe([
            ['day' => '2027-03-01', 'school_day' => true, 'working_day' => true, 'status' => 'present'],
            ['day' => '2027-03-02', 'school_day' => true, 'working_day' => true, 'status' => 'absent'],
            ['day' => '2027-03-03', 'school_day' => true, 'working_day' => true, 'status' => 'leave'],
            ['day' => '2027-03-04', 'school_day' => true, 'working_day' => true, 'status' => 'not_marked'],
            ['day' => '2027-03-05', 'school_day' => false, 'working_day' => false, 'status' => null],
            ['day' => '2027-03-06', 'school_day' => false, 'working_day' => false, 'status' => null],
            ['day' => '2027-03-07', 'school_day' => false, 'working_day' => false, 'status' => null],
            ['day' => '2027-03-08', 'school_day' => true, 'working_day' => true, 'status' => 'not_marked'],
            ['day' => '2027-03-09', 'school_day' => true, 'working_day' => true, 'status' => 'not_marked'],
            ['day' => '2027-03-10', 'school_day' => true, 'working_day' => true, 'status' => 'not_marked'],
            // Tomorrow is a school day still to come.
            ['day' => '2027-03-11', 'school_day' => true, 'working_day' => true, 'status' => null],
        ])
        ->and(array_filter(array_column(array_slice($days, 10), 'status')))->toBe([]);

    // February: before the academic year's first day (15 February) nothing is a school day; from it, every weekday.
    $february = staffMonthDays(myMonth($school, $user, '?month=2027-02')->assertOk());
    expect($february)->toHaveCount(28)
        ->and(array_column($february, 'status', 'day'))->toMatchArray(['2027-02-12' => null, '2027-02-13' => null, '2027-02-15' => 'not_marked', '2027-02-20' => null]);

    // Not a month ahead, nor a malformed one.
    myMonth($school, $user, '?month=2027-04')->assertStatus(422)->assertJsonPath('errors.month', ['Choose this month or an earlier one.']);
    myMonth($school, $user, '?month=2027-3')->assertStatus(422)->assertJsonPath('code', 'validation.failed');

    inSchool($school, function () use ($karma): void {
        // The source and time of the check-in come with the day.
        $first = app(StaffDayStatuses::class)->forStaff($karma->id, CarbonImmutable::parse('2027-03-01'), CarbonImmutable::parse('2027-03-01'))[0];
        expect([$first['source'], $first['checked_in_at']?->toIso8601ZuluString()])->toBe([StaffDaySource::CheckIn, '2027-03-01T02:30:00Z']);

        // Someone who joined on Monday 8 March is not "not marked" before it.
        $dorji = Staff::factory()->create(['joined_on' => '2027-03-08']);
        expect(dayStatuses($dorji->id, '2027-03-04', '2027-03-09', all: true))->toBe([
            '2027-03-04' => null, '2027-03-05' => null, '2027-03-06' => null, '2027-03-07' => null, '2027-03-08' => 'not_marked', '2027-03-09' => 'not_marked',
        ]);

        // Everyone's day: each person not archived who had joined by then.
        Staff::factory()->create(['archived_at' => now()]);
        $thursday = app(StaffDayStatuses::class)->forDay(CarbonImmutable::parse('2027-03-04'));
        expect(array_keys($thursday))->toBe([$karma->id])
            ->and($thursday[$karma->id])->toBe(['status' => 'not_marked', 'source' => null, 'checked_in_at' => null, 'leave_request_id' => null]);
        $today = app(StaffDayStatuses::class)->forDay(CarbonImmutable::parse('2027-03-10'));
        expect(array_keys($today))->toEqualCanonicalizing([$karma->id, $dorji->id])
            ->and(array_column($today, 'status'))->toBe(['not_marked', 'not_marked']);
        expect(array_column(app(StaffDayStatuses::class)->forDay(CarbonImmutable::parse('2027-03-02')), 'status'))->toBe(['absent'])
            ->and(array_column(app(StaffDayStatuses::class)->forDay(CarbonImmutable::parse('2027-03-06')), 'status'))->toBe([null])
            ->and(array_column(app(StaffDayStatuses::class)->forDay(CarbonImmutable::parse('2027-03-11')), 'status'))->toBe([null, null]);
    });
});

it('ranks a present row above every other source', function (): void {
    [$school, , $karma] = staffMonthSchool();
    ActsInSchool::setupAdmin($school);
    LeaveLedgers::grantNow();

    // Karma's approved leave covers 1 to 4 March, yet he checked in on the 1st and the office marked him present on
    // the 4th: present, whoever wrote it, ranks above the leave. The leave ranks above the office's absent mark of the
    // 2nd (T32, L4).
    $leave = LeaveLedgers::waiting($karma, LeaveSystemKey::Casual, '2027-03-01', '2027-03-04', 4, 2027);
    LeaveLedgers::approve($leave);
    StaffAttendanceDay::factory()->create(['staff_id' => $karma->id, 'date' => '2027-03-04', 'status' => StaffDayStatus::Present, 'source' => StaffDaySource::Office]);

    expect(dayStatuses($karma->id, '2027-03-01', '2027-03-04'))->toBe([
        '2027-03-01' => 'present', '2027-03-02' => 'leave', '2027-03-03' => 'leave', '2027-03-04' => 'present',
    ]);
    $fourth = app(StaffDayStatuses::class)->forDay(CarbonImmutable::parse('2027-03-04'))[$karma->id];
    expect([$fourth['status'], $fourth['source'], $fourth['leave_request_id']])->toBe(['present', StaffDaySource::Office, null]);
    $second = app(StaffDayStatuses::class)->forDay(CarbonImmutable::parse('2027-03-02'))[$karma->id];
    expect($second)->toBe(['status' => 'leave', 'source' => StaffDaySource::LeaveApproval, 'checked_in_at' => null, 'leave_request_id' => $leave->id]);
    $secondInMonth = app(StaffDayStatuses::class)->forStaff($karma->id, CarbonImmutable::parse('2027-03-02'), CarbonImmutable::parse('2027-03-02'))[0];
    expect([$secondInMonth['status'], $secondInMonth['source']])->toBe(['leave', StaffDaySource::LeaveApproval]);

    // Approved leave decides a school day up to today only: not the weekend inside it, not a day still to come. A
    // waiting, rejected or cancelled request decides nothing.
    $next = LeaveLedgers::waiting($karma, LeaveSystemKey::Casual, '2027-03-05', '2027-03-11', 4, 2027);
    LeaveLedgers::approve($next);
    LeaveLedgers::waiting($karma, LeaveSystemKey::Medical, '2027-03-12', '2027-03-12', 1, 2027);
    expect(dayStatuses($karma->id, '2027-03-05', '2027-03-12', all: true))->toBe([
        '2027-03-05' => null, '2027-03-06' => null, '2027-03-07' => null, '2027-03-08' => 'leave', '2027-03-09' => 'leave',
        '2027-03-10' => 'leave', '2027-03-11' => null, '2027-03-12' => null,
    ]);
    // The office's view of one day says the same of a day still to come inside approved leave: no status, no request.
    $tomorrow = app(StaffDayStatuses::class)->forDay(CarbonImmutable::parse('2027-03-11'))[$karma->id];
    expect([$tomorrow['status'], $tomorrow['source'], $tomorrow['leave_request_id']])->toBe([null, null, null]);
});

it('counts a month for the app', function (): void {
    [$school, $user, $karma] = staffMonthSchool();
    // A leave mark on Saturday 6 March (leave counted in calendar days) shows on the day but is no school day counted.
    inSchool($school, fn () => StaffAttendanceDay::factory()->create(['staff_id' => $karma->id, 'date' => '2027-03-06', 'status' => StaffDayStatus::Leave, 'source' => StaffDaySource::LeaveApproval]));

    $month = myMonth($school, $user)->assertOk();
    // This month when none is asked: school days 1 to 4 and 8 to 10 so far.
    expect($month->json('data.counts'))->toBe(['present' => 1, 'leave' => 1, 'absent' => 1, 'not_marked' => 4])
        ->and($month->json('data.days'))->toHaveCount(31)
        ->and($month->json('data.days.5'))->toBe(['day' => '2027-03-06', 'school_day' => false, 'working_day' => false, 'status' => 'leave'])
        ->and($month->json('data.today'))->toBe(['day' => '2027-03-10', 'school_day' => true, 'working_day' => true, 'status' => 'not_marked', 'source' => null, 'checked_in_at' => null]);

    // Checked in, today counts as present.
    Sanctum::actingAs($user);
    http()->postJson("/api/v1/schools/{$school->id}/staff-attendance/check-in")->assertOk();
    $month = myMonth($school, $user)->assertOk();
    expect($month->json('data.counts'))->toBe(['present' => 2, 'leave' => 1, 'absent' => 1, 'not_marked' => 3])
        ->and($month->json('data.today'))->toBe(['day' => '2027-03-10', 'school_day' => true, 'working_day' => true, 'status' => 'present', 'source' => 'check_in', 'checked_in_at' => '2027-03-10T04:00:00Z']);

    // An earlier month counts every school day of it; today stays today.
    $february = myMonth($school, $user, '?month=2027-02')->assertOk();
    expect($february->json('data.counts'))->toBe(['present' => 0, 'leave' => 0, 'absent' => 0, 'not_marked' => 10])
        ->and($february->json('data.today.day'))->toBe('2027-03-10');
});

it('decides "up to today" by the school\'s date, and approved leave only on the days it covers (review minor 5)', function (): void {
    [$school] = staffMonthSchool();
    ActsInSchool::setupAdmin($school);
    $pema = Staff::factory()->create(['joined_on' => '2027-02-01']);
    LeaveLedgers::grantNow();
    // Approved on Tuesday 9 March in the morning: Wednesday 3 to Thursday 4, and Wednesday 10 to Thursday 11. Neither
    // covers the 9th, so no day is marked.
    Carbon::setTestNow('2027-03-09 04:00:00');
    $first = LeaveLedgers::approve(LeaveLedgers::waiting($pema, LeaveSystemKey::Casual, '2027-03-03', '2027-03-04', 2, 2027));
    LeaveLedgers::approve(LeaveLedgers::waiting($pema, LeaveSystemKey::Casual, '2027-03-10', '2027-03-11', 2, 2027));
    expect(StaffAttendanceDay::query()->where('staff_id', $pema->id)->exists())->toBeFalse();

    // 19:00 UTC on the 9th is 01:00 on Wednesday 10 March in Thimphu: the 10th is today, the 11th is still to come.
    Carbon::setTestNow('2027-03-09 19:00:00');
    expect(dayStatuses($pema->id, '2027-03-01', '2027-03-11', all: true))->toBe([
        '2027-03-01' => 'not_marked', '2027-03-02' => 'not_marked', '2027-03-03' => 'leave', '2027-03-04' => 'leave',
        '2027-03-05' => null, '2027-03-06' => null, '2027-03-07' => null, '2027-03-08' => 'not_marked', '2027-03-09' => 'not_marked',
        '2027-03-10' => 'leave', '2027-03-11' => null,
    ]);
    $today = app(StaffDayStatuses::class)->forDay(CarbonImmutable::parse('2027-03-10'))[$pema->id];
    expect([$today['status'], $today['source']])->toBe(['leave', StaffDaySource::LeaveApproval])
        ->and(app(StaffDayStatuses::class)->forDay(CarbonImmutable::parse('2027-03-03'))[$pema->id]['leave_request_id'])->toBe($first->id)
        ->and(app(StaffDayStatuses::class)->forDay(CarbonImmutable::parse('2027-03-11'))[$pema->id]['status'])->toBeNull();
});
