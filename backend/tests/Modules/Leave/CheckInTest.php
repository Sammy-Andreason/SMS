<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\CheckIn;
use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClosure;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SyncRolePermissions;
use App\Platform\Http\Problem;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ActsInSchool;

/*
 * Checking in from the app (plan L3, T33). The clock is Wednesday 10 March 2027 at 19:00 UTC, which is already
 * Thursday 11 March in Thimphu: the day is the school's, the time the server's.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-03-10 19:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * A school in its 2027 academic year, with a facilitator who has a staff record.
 *
 * @return array{School, User, Staff}
 */
function checkInSchool(): array
{
    $school = School::factory()->create();
    $user = ActsInSchool::userWithRole($school, Role::Facilitator, 'karma@example.com');
    inSchool($school, fn () => AcademicYear::factory()->current()->create(['name' => '2027', 'starts_on' => '2027-02-15', 'ends_on' => '2027-12-15']));

    return [$school, $user, ActsInSchool::staffOf($school, 'karma@example.com')];
}

/** @return TestResponse<JsonResponse> */
function checkInAs(School $school, User $user): TestResponse
{
    Sanctum::actingAs($user);

    return http()->postJson("/api/v1/schools/{$school->id}/staff-attendance/check-in");
}

/** @return list<array{string, string, string, string|null}> the school's day rows: date, status, source, checked_in_at */
function staffDayRows(School $school): array
{
    return inSchool($school, fn (): array => array_values(StaffAttendanceDay::query()->orderBy('date')->get()->map(fn (StaffAttendanceDay $day): array => [
        $day->date->toDateString(), $day->status->value, $day->source->value, $day->checked_in_at?->toIso8601ZuluString(),
    ])->all()));
}

it('checks in once at the server time and answers the same day on a second call', function (): void {
    [$school, $user, $staff] = checkInSchool();

    $first = checkInAs($school, $user)->assertOk()->assertExactJson(['data' => [
        'day' => '2027-03-11', 'status' => 'present', 'source' => 'check_in', 'checked_in_at' => '2027-03-10T19:00:00Z',
    ]]);

    // Two hours later, a second tap: the first check-in, unchanged, and still one row.
    Carbon::setTestNow('2027-03-10 21:00:00');
    expect(checkInAs($school, $user)->assertOk()->json())->toBe($first->json())
        ->and(staffDayRows($school))->toBe([['2027-03-11', 'present', 'check_in', '2027-03-10T19:00:00Z']]);

    $row = inSchool($school, fn (): StaffAttendanceDay => StaffAttendanceDay::query()->sole());
    expect($row->staff_id)->toBe($staff->id)
        ->and($row->marked_by_user_id)->toBeNull();

    // The next school day is a new day.
    Carbon::setTestNow('2027-03-15 02:00:00');
    checkInAs($school, $user)->assertOk()->assertJsonPath('data.day', '2027-03-15')->assertJsonPath('data.checked_in_at', '2027-03-15T02:00:00Z');
    expect(staffDayRows($school))->toHaveCount(2);
});

it('refuses check-in on a weekend and on a holiday', function (): void {
    [$school, $user] = checkInSchool();
    inSchool($school, fn () => SchoolClosure::factory()->create(['name' => 'Losar', 'first_day' => '2027-03-12', 'last_day' => '2027-03-12']));

    // Saturday 13 March, then the holiday on Friday 12 March, then a day before the academic year.
    foreach (['2027-03-13 04:00:00', '2027-03-12 04:00:00', '2027-02-10 04:00:00'] as $now) {
        Carbon::setTestNow($now);
        checkInAs($school, $user)->assertStatus(422)
            ->assertJsonPath('code', 'staff_attendance.not_a_school_day')
            ->assertJsonPath('detail', 'This is not a working day, so there is no attendance to mark.');
    }

    expect(staffDayRows($school))->toBe([]);
});

it('refuses check-in over an office absent or leave mark, naming it', function (): void {
    [$school, $user, $staff] = checkInSchool();
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    inSchool($school, fn () => StaffAttendanceDay::factory()->create([
        'staff_id' => $staff->id, 'date' => '2027-03-11', 'status' => StaffDayStatus::Absent, 'source' => StaffDaySource::Office, 'marked_by_user_id' => $principal->id,
    ]));

    checkInAs($school, $user)->assertStatus(409)
        ->assertJsonPath('code', 'staff_attendance.already_marked')
        ->assertJsonPath('detail', 'The office has already marked you absent today. Ask them if it needs changing.');

    inSchool($school, fn () => StaffAttendanceDay::query()->sole()->update(['status' => StaffDayStatus::Leave]));
    checkInAs($school, $user)->assertStatus(409)
        ->assertJsonPath('detail', 'The office has already marked you on leave today. Ask them if it needs changing.');

    expect(staffDayRows($school))->toBe([['2027-03-11', 'leave', 'office', null]]);
});

it('turns a leave mark written by an approval into present when the person comes in after all', function (): void {
    [$school, $user, $staff] = checkInSchool();
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    inSchool($school, fn () => StaffAttendanceDay::factory()->create([
        'staff_id' => $staff->id, 'date' => '2027-03-11', 'status' => StaffDayStatus::Leave, 'source' => StaffDaySource::LeaveApproval, 'marked_by_user_id' => $principal->id,
    ]));

    checkInAs($school, $user)->assertOk()->assertExactJson(['data' => [
        'day' => '2027-03-11', 'status' => 'present', 'source' => 'check_in', 'checked_in_at' => '2027-03-10T19:00:00Z',
    ]]);

    $row = inSchool($school, fn (): StaffAttendanceDay => StaffAttendanceDay::query()->sole());
    expect([$row->status, $row->source, $row->marked_by_user_id])->toBe([StaffDayStatus::Present, StaffDaySource::CheckIn, null]);
});

it('lets a staff member with only a custom role check in', function (): void {
    // Review Focus 3: a cook whose only role is a custom one, with nothing ticked on it (T37).
    [$school] = checkInSchool();
    inSchool($school, function (): void {
        $cook = SchoolRole::factory()->create(['name' => 'Cook']);
        $staff = Staff::factory()->create(['email' => 'cook@example.com']);
        StaffRole::factory()->forRole($cook)->create(['staff_id' => $staff->id]);
    });
    app(SyncRolePermissions::class)->syncEverySchool();
    $cook = app(IdentityBinder::class)->onVerified(Identifier::parse('cook@example.com') ?? throw new LogicException('not an email'));

    checkInAs($school, $cook)->assertOk()->assertJsonPath('data.status', 'present');
    Sanctum::actingAs($cook);
    http()->getJson("/api/v1/schools/{$school->id}/staff-attendance/me")->assertOk()->assertJsonPath('data.today.status', 'present');

    expect(inSchool($school, fn (): string => StaffAttendanceDay::query()->sole()->staff_id))
        ->toBe(ActsInSchool::staffOf($school, 'cook@example.com')->id);
});

it('answers 403 leave.not_staff to a parent-only user and to support', function (): void {
    [$school] = checkInSchool();
    $parent = ActsInSchool::userWithRole($school, Role::Parent);
    $support = ActsInSchool::userWithRole($school, Role::Support);

    // The Action asks who is checking in before what they hold: anyone with no staff record here is told so.
    foreach ([fn () => ActsInSchool::signedIn($school, $parent), fn () => ActsInSchool::asSupport($school, $support)] as $signIn) {
        $signIn();
        $refused = null;
        try {
            app(CheckIn::class)->handle();
        } catch (Problem $e) {
            $refused = $e;
        }
        expect([$refused?->getStatusCode(), $refused?->problemCode])->toBe([403, 'leave.not_staff'])
            ->and(__('leave.not_staff'))->toBe('Only a member of staff of this school can do this.');
        ActsInSchool::none();
    }

    foreach ([$parent, $support] as $user) {
        // Over the API the route's permission answers first: neither holds staff.attendance.check_in, so both get the
        // route guard's refusal (RouteAuthorisationTest pins school.forbidden for every denied role, ruling T128).
        checkInAs($school, $user)->assertForbidden()->assertJsonPath('code', 'school.forbidden');
        Sanctum::actingAs($user);
        http()->getJson("/api/v1/schools/{$school->id}/staff-attendance/me")->assertForbidden()->assertJsonPath('code', 'school.forbidden');
    }

    expect(staffDayRows($school))->toBe([]);
});

it('refuses check-in on a day before the person joined, and checks in from the day they joined (review Minor 5)', function (): void {
    [$school, $user, $staff] = checkInSchool();
    inSchool($school, fn () => Staff::query()->whereKey($staff->id)->update(['joined_on' => '2027-03-12']));

    // Thursday 11 March in Thimphu: the day before. Answered as a day with no attendance to mark for them (T221).
    checkInAs($school, $user)->assertStatus(422)
        ->assertJsonPath('code', 'staff_attendance.not_a_school_day')
        ->assertJsonPath('detail', 'This is not a working day, so there is no attendance to mark.');
    expect(staffDayRows($school))->toBe([]);

    // Friday 12 March, the day they joined.
    Carbon::setTestNow('2027-03-12 02:00:00');
    checkInAs($school, $user)->assertOk()->assertJsonPath('data.day', '2027-03-12');
});

it('checks in over an office mark that approved leave hides, and only then (review I1)', function (): void {
    [$school, $user, $staff] = checkInSchool();
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    $leave = fn (string $from, string $to, LeaveRequestStatus $status) => inSchool($school, function () use ($staff, $principal, $from, $to, $status): void {
        $request = LeaveRequest::factory()->create([
            'staff_id' => $staff->id, 'from_date' => $from, 'to_date' => $to, 'days' => 1,
            'status' => $status === LeaveRequestStatus::Cancelled ? $status : LeaveRequestStatus::Waiting,
            'cancelled_at' => $status === LeaveRequestStatus::Cancelled ? now() : null,
        ]);
        if ($status === LeaveRequestStatus::Approved) {
            $request->forceFill(['status' => $status, 'decision' => ApprovalDecision::Approved, 'decided_at' => now(), 'decided_by_user_id' => $principal->id])->save();
        }
    });
    inSchool($school, fn () => StaffAttendanceDay::factory()->create([
        'staff_id' => $staff->id, 'date' => '2027-03-11', 'status' => StaffDayStatus::Absent, 'source' => StaffDaySource::Office, 'marked_by_user_id' => $principal->id,
    ]));

    // Leave that does not cover today, or is not approved, hides nothing: the office's mark still refuses.
    $leave('2027-03-10', '2027-03-10', LeaveRequestStatus::Approved);
    $leave('2027-03-12', '2027-03-12', LeaveRequestStatus::Approved);
    $leave('2027-03-11', '2027-03-11', LeaveRequestStatus::Cancelled);
    checkInAs($school, $user)->assertStatus(409)->assertJsonPath('code', 'staff_attendance.already_marked');

    // Approved leave on today (made before T216, or by a mark written before the approval): every screen shows leave,
    // so the hidden absent row must not stop her coming in.
    $leave('2027-03-11', '2027-03-11', LeaveRequestStatus::Approved);
    checkInAs($school, $user)->assertOk()->assertExactJson(['data' => [
        'day' => '2027-03-11', 'status' => 'present', 'source' => 'check_in', 'checked_in_at' => '2027-03-10T19:00:00Z',
    ]]);
    expect(staffDayRows($school))->toBe([['2027-03-11', 'present', 'check_in', '2027-03-10T19:00:00Z']]);
});
