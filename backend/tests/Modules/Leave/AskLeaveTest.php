<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\AdjustLeaveBalance;
use App\Modules\Leave\Actions\ArchiveLeaveType;
use App\Modules\Leave\Actions\AskLeave;
use App\Modules\Leave\Actions\CancelLeave;
use App\Modules\Leave\Actions\SaveLeaveType;
use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\LedgerKind;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeavePolicyVersion;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\Leave\Queries\LeaveDeciders;
use App\Modules\Leave\Queries\LeaveOverlaps;
use App\Modules\Leave\Support\StartingLeaveTypes;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\SchoolLogin;
use App\Platform\Identity\SubjectKind;
use App\Platform\Notifications\Models\InboxNotification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\ChildLeaves;
use Tests\Support\LeaveAsks;
use Tests\Support\LeaveLedgers;

/*
 * Asking for leave (plan L4, T22 to T25, T40). The clock is Wednesday 10 March 2027, 10:00 in Thimphu: leave year 2027
 * (the January start), granted. Karma Dorji asks; Pema Choden (principal) and Deki Wangmo (school admin) decide.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-03-10 04:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * @param  array<string, mixed>  $input
 * @return array{int, string, string}
 */
function askRefusal(LeaveAsks $f, array $input = []): array
{
    return LeaveAsks::refusal(fn () => $f->ask($f->karma, $input));
}

it('asks for three school days over a weekend and stores 3 days, waiting', function (): void {
    $f = LeaveAsks::school();

    // Friday 12 to Tuesday 16 March: Friday, Monday and Tuesday; the weekend is not counted.
    $id = strtolower((string) Str::uuid7());
    $request = $f->ask($f->karma, ['id' => $id, 'from_date' => '2027-03-12', 'to_date' => '2027-03-16', 'reason' => '  A family wedding in Paro  ']);

    $stored = LeaveRequest::query()->sole();
    expect($stored->id)->toBe($id)->toBe($request->id)
        ->and($stored->staff_id)->toBe($f->karmaStaff->id)
        ->and($stored->leave_type_id)->toBe(LeaveLedgers::type(LeaveSystemKey::Casual)->id)
        ->and([$stored->from_date->toDateString(), $stored->to_date->toDateString(), $stored->half_day])->toBe(['2027-03-12', '2027-03-16', false])
        ->and($stored->days)->toBe(3.0)
        ->and($stored->leave_year)->toBe(2027)
        ->and($stored->reason)->toBe('A family wedding in Paro')
        ->and($stored->status)->toBe(LeaveRequestStatus::Waiting)
        ->and($stored->submitted_by_user_id)->toBe($f->karma->id)
        ->and($stored->submitted_at?->toIso8601ZuluString())->toBe('2027-03-10T04:00:00Z')
        ->and([$stored->decision, $stored->decided_at, $stored->cancelled_at])->toBe([null, null, null]);

    // The days are held back from the balance.
    $casual = LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Casual, 2027);
    expect([$casual->balance, $casual->waiting, $casual->available])->toBe([10.0, 3.0, 7.0]);

    // The same id again is the same request, unchanged, before any rule (it would overlap itself otherwise).
    $again = $f->ask($f->karma, ['id' => $id, 'from_date' => '2027-03-22', 'to_date' => '2027-03-22', 'reason' => 'Changed']);
    expect($again->id)->toBe($id)
        ->and($again->wasRecentlyCreated)->toBeFalse()
        ->and($again->days)->toBe(3.0)
        ->and(LeaveRequest::query()->count())->toBe(1);

    // An id of another staff member's request is not theirs to see.
    $other = $f->ask($f->principal, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22']);
    expect(askRefusal($f, ['id' => $other->id]))->toBe([409, 'resource.id_conflict', 'That id is already in use. Create the item with a new id.']);
});

it('stores 0.5 for a half day and refuses a half day over two days or on a holiday', function (): void {
    $f = LeaveAsks::school();
    ChildLeaves::holiday($f->school, '2027-03-19');

    $half = $f->ask($f->karma, ['from_date' => '2027-03-15', 'to_date' => '2027-03-15', 'half_day' => true]);
    expect([$half->half_day, $half->days])->toBe([true, 0.5])
        ->and(LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Casual, 2027)->available)->toBe(9.5);

    expect(askRefusal($f, ['from_date' => '2027-03-16', 'to_date' => '2027-03-17', 'half_day' => true]))
        ->toBe([422, 'leave.request.half_day_single_day', 'A half day must be a single working day.']);
    // A half day on the holiday has no school day at all, which is refused first (step 4 before step 5).
    expect(askRefusal($f, ['from_date' => '2027-03-19', 'to_date' => '2027-03-19', 'half_day' => true]))
        ->toBe([422, 'leave.request.no_school_day', 'These dates fall on a weekend, a holiday or a break you do not work. They are not counted as leave.']);
    // Over a weekend and the holiday, two days: still no school day, before the half day's own rule.
    expect(askRefusal($f, ['from_date' => '2027-03-19', 'to_date' => '2027-03-21', 'half_day' => true])[1])->toBe('leave.request.no_school_day');

    // A half day as "1" from a form is a half day; a half day on a school day counts the same for a calendar-day type.
    $maternity = $f->ask($f->karma, ['type' => LeaveSystemKey::Maternity, 'from_date' => '2027-03-18', 'to_date' => '2027-03-18', 'half_day' => '1']);
    expect([$maternity->half_day, $maternity->days])->toBe([true, 0.5]);
    expect(LeaveRequest::query()->count())->toBe(2);
});

it('refuses reversed dates, a span with no school day, a first day in a past leave year or two years ahead, and a span over 366 days', function (): void {
    $f = LeaveAsks::school();

    expect(askRefusal($f, ['from_date' => '2027-03-17', 'to_date' => '2027-03-15']))
        ->toBe([422, 'leave.request.dates_reversed', 'The last day is before the first day.']);
    // Reversed and in a past year: the dates are told first.
    expect(askRefusal($f, ['from_date' => '2026-12-15', 'to_date' => '2026-12-14'])[1])->toBe('leave.request.dates_reversed');

    // A weekend; the school break after the academic year's last day (Review Focus 4).
    foreach ([['2027-03-13', '2027-03-14'], ['2027-12-16', '2027-12-31']] as [$from, $to]) {
        expect(askRefusal($f, ['from_date' => $from, 'to_date' => $to]))
            ->toBe([422, 'leave.request.no_school_day', 'These dates fall on a weekend, a holiday or a break you do not work. They are not counted as leave.']);
    }

    // A first day in leave year 2026, or in 2029 (two years ahead), whatever the last day.
    foreach ([['2026-12-15', '2027-03-15'], ['2029-03-01', '2029-03-01']] as [$from, $to]) {
        expect(askRefusal($f, ['from_date' => $from, 'to_date' => $to]))
            ->toBe([422, 'leave.request.outside_leave_year', 'Leave can be asked for this leave year or the next one only, and not for days before you joined. Choose other dates.']);
    }

    // 367 days from Monday 15 March: too long, though maternity leave counts every day. 366 are taken to the balance.
    expect(askRefusal($f, ['type' => LeaveSystemKey::Maternity, 'from_date' => '2027-03-15', 'to_date' => '2028-03-15']))
        ->toBe([422, 'leave.request.too_long', 'Leave can be at most 366 days at a time. Ask for a shorter time.']);
    expect(askRefusal($f, ['type' => LeaveSystemKey::Maternity, 'from_date' => '2027-03-15', 'to_date' => '2028-03-14']))
        ->toBe([409, 'leave.request.over_balance', 'This is 366 days, but you have 180 days of maternity leave left.']);

    expect(LeaveRequest::query()->count())->toBe(0);
});

it('refuses a first day in a leave year already closed for the type, so no approval can take a closed year below zero', function (): void {
    $f = LeaveAsks::school();

    // 2028 opened for Karma's casual leave alone (as a year turn does, per type), while the clock is still in December
    // 2027: 2027 is closed for his casual leave, its free days carried or lapsed, so a request charged to it is refused
    // whatever the clock says. His medical leave of 2027 is still open.
    Carbon::setTestNow('2027-12-01 04:00:00');
    $casual = LeaveLedgers::type(LeaveSystemKey::Casual);
    inSchool($f->school, fn () => LeaveYearOpening::factory()->create([
        'staff_id' => $f->karmaStaff->id, 'leave_type_id' => $casual->id, 'leave_year' => 2028,
        'policy_version_id' => LeavePolicyVersion::query()->where('leave_type_id', $casual->id)->value('id'),
    ]));
    expect(askRefusal($f, ['from_date' => '2027-12-13', 'to_date' => '2027-12-14']))
        ->toBe([422, 'leave.request.outside_leave_year', 'Leave can be asked for this leave year or the next one only, and not for days before you joined. Choose other dates.']);
    expect($f->ask($f->karma, ['type' => LeaveSystemKey::Medical, 'from_date' => '2027-12-13', 'to_date' => '2027-12-14'])->leave_year)->toBe(2027);
    // Another staff member's casual leave of 2027 is open too.
    expect($f->ask($f->principal, ['from_date' => '2027-12-13', 'to_date' => '2027-12-14'])->leave_year)->toBe(2027);

    // A back-dated ask: on Monday 3 January 2028, once the daily run opened 2028, for 6 and 7 December 2027.
    Carbon::setTestNow('2028-01-03 04:00:00');
    ActsInSchool::signedIn($f->school, $f->admin);
    LeaveLedgers::runDaily();
    expect(askRefusal($f, ['type' => LeaveSystemKey::Medical, 'from_date' => '2027-12-06', 'to_date' => '2027-12-07'])[1])->toBe('leave.request.outside_leave_year');
    expect(LeaveRequest::query()->count())->toBe(2);
});

it('refuses a first day in next leave year with year_not_open, naming when it opens, and takes it once the clock moves into that year and the daily job has opened it', function (): void {
    $f = LeaveAsks::school();

    // In December, for Wednesday 16 February 2028: charged to 2028, which opens on its first day.
    Carbon::setTestNow('2027-12-20 04:00:00');
    expect(askRefusal($f, ['from_date' => '2028-02-16', 'to_date' => '2028-02-16']))
        ->toBe([409, 'leave.request.year_not_open', 'Leave for 2028 opens on 1 Jan 2028. Ask again from then.']);

    // 06:10 on 1 January in Thimphu: leave year 2028 has begun, but the 00:30 UTC run has not opened it yet.
    Carbon::setTestNow('2028-01-01 00:10:00');
    expect(askRefusal($f, ['from_date' => '2028-02-16', 'to_date' => '2028-02-16']))
        ->toBe([409, 'leave.request.year_not_open', 'Leave for 2028 opens on 1 Jan 2028. Ask again from then.']);

    // The run opens it; the same request is taken, against 2028's days.
    Carbon::setTestNow('2028-01-01 00:30:00');
    LeaveLedgers::runDaily();
    $request = $f->ask($f->karma, ['from_date' => '2028-02-16', 'to_date' => '2028-02-16']);
    expect([$request->leave_year, $request->days])->toBe([2028, 1.0])
        ->and(LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Casual, 2028)->available)->toBe(9.0);
});

it('refuses year_not_open with the "not set up yet" detail before the school\'s first Grant now, and for a type added today before it is opened', function (): void {
    $f = LeaveAsks::school(grant: false);
    ActsInSchool::signedIn($f->school, $f->admin);
    app(StartingLeaveTypes::class)->seedIfNone();

    expect(askRefusal($f))->toBe([409, 'leave.request.year_not_open', 'Leave days for this year are not set up yet. Ask the office.']);

    // Grant now, then a type added today: the school has opened years, so the detail names when the type opens (the
    // next daily run, Thursday 11 March at 06:30 in Thimphu).
    ActsInSchool::signedIn($f->school, $f->admin);
    LeaveLedgers::grantNow();
    $study = app(SaveLeaveType::class)->handle(null, ['name' => 'Study leave', 'is_paid' => false, 'counting' => 'school_days', 'yearly_days' => '5', 'carries_forward' => false, 'effective_year' => 2027]);
    expect(askRefusal($f, ['type' => $study->id]))
        ->toBe([409, 'leave.request.year_not_open', 'Leave for 2027 opens on 11 Mar 2027. Ask again from then.']);
    expect($f->ask($f->karma)->days)->toBe(3.0);

    // The run opens it.
    Carbon::setTestNow('2027-03-11 00:30:00');
    LeaveLedgers::runDaily();
    expect($f->ask($f->karma, ['type' => $study->id, 'from_date' => '2027-03-22', 'to_date' => '2027-03-23'])->days)->toBe(2.0);
});

it('counts calendar days for maternity leave, crossing the year start against the first day\'s year', function (): void {
    $f = LeaveAsks::school();

    // Wednesday 1 December 2027 to Saturday 29 January 2028: 31 + 29 days, every one counted, all charged to 2027.
    $request = $f->ask($f->karma, ['type' => LeaveSystemKey::Maternity, 'from_date' => '2027-12-01', 'to_date' => '2028-01-29']);
    expect([$request->days, $request->leave_year])->toBe([60.0, 2027]);

    $maternity = LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Maternity, 2027);
    expect([$maternity->balance, $maternity->waiting, $maternity->available])->toBe([180.0, 60.0, 120.0])
        ->and(LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Maternity, 2028)->waiting)->toBe(0.0);

    // A school-day type counts its school days only: Monday 22 to Tuesday 30 November, 7 weekdays.
    $earned = $f->ask($f->karma, ['type' => LeaveSystemKey::Earned, 'from_date' => '2027-11-22', 'to_date' => '2027-11-30']);
    expect($earned->days)->toBe(7.0);
});

it('refuses an overlap with a waiting or approved request, and allows one over a rejected or cancelled request', function (): void {
    $f = LeaveAsks::school();
    $waiting = $f->ask($f->karma);

    expect(askRefusal($f, ['type' => LeaveSystemKey::Medical, 'from_date' => '2027-03-17', 'to_date' => '2027-03-18']))
        ->toBe([409, 'leave.request.overlaps', 'You already have a waiting request for Mon 15 Mar to Wed 17 Mar.']);

    // Overlapping and over the balance: the overlap is told first.
    expect(askRefusal($f, ['from_date' => '2027-03-17', 'to_date' => '2027-04-30'])[1])->toBe('leave.request.overlaps');

    $f->approve($f->principal, $waiting);
    expect(askRefusal($f, ['from_date' => '2027-03-16', 'to_date' => '2027-03-16']))
        ->toBe([409, 'leave.request.overlaps', 'You already have an approved request for Mon 15 Mar to Wed 17 Mar.']);

    // A single day is named as one day.
    $single = $f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22']);
    expect(askRefusal($f, ['from_date' => '2027-03-22', 'to_date' => '2027-03-23'])[2])->toBe('You already have a waiting request for Mon 22 Mar.');

    // Cancelled, the day is free again; rejected, the same.
    app(CancelLeave::class)->handle($single);
    $again = $f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22']);
    $again->forceFill(['status' => LeaveRequestStatus::Rejected, 'decision' => ApprovalDecision::Rejected, 'decided_at' => now(), 'decided_by_user_id' => $f->principal->id])->save();
    expect($f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-23'])->days)->toBe(2.0);

    // Another staff member's days are theirs.
    expect($f->ask($f->principal)->days)->toBe(3.0);

    // The deciders see who else is away (T29): the other staff's waiting and approved requests over the days.
    $overlaps = app(LeaveOverlaps::class)->during(CarbonImmutable::parse('2027-03-15'), CarbonImmutable::parse('2027-03-31'), $f->principalStaff->id);
    expect($overlaps)->toBe([
        ['staff_id' => $f->karmaStaff->id, 'name' => 'Karma Dorji', 'type' => 'Casual leave', 'from_date' => '2027-03-15', 'to_date' => '2027-03-17', 'half_day' => false, 'status' => 'approved'],
        ['staff_id' => $f->karmaStaff->id, 'name' => 'Karma Dorji', 'type' => 'Casual leave', 'from_date' => '2027-03-22', 'to_date' => '2027-03-23', 'half_day' => false, 'status' => 'waiting'],
    ]);
    expect(app(LeaveOverlaps::class)->during(CarbonImmutable::parse('2027-03-16'), CarbonImmutable::parse('2027-03-16'), $f->karmaStaff->id))
        ->toBe([['staff_id' => $f->principalStaff->id, 'name' => 'Pema Choden', 'type' => 'Casual leave', 'from_date' => '2027-03-15', 'to_date' => '2027-03-17', 'half_day' => false, 'status' => 'waiting']]);
});

it('refuses more days than the balance minus waiting requests, naming what is left', function (): void {
    $f = LeaveAsks::school();

    // Medical leave, 10 days and nothing waiting: Thursday 1 to Thursday 15 April is 11 school days.
    expect(askRefusal($f, ['type' => LeaveSystemKey::Medical, 'from_date' => '2027-04-01', 'to_date' => '2027-04-15']))
        ->toBe([409, 'leave.request.over_balance', 'This is 11 days, but you have 10 days of medical leave left.']);

    // Casual leave: 5 waiting (Monday 15 to Friday 19 March), so 5 left; 6 is refused, exactly 5 is taken.
    $f->ask($f->karma, ['from_date' => '2027-03-15', 'to_date' => '2027-03-19']);
    expect(askRefusal($f, ['from_date' => '2027-03-22', 'to_date' => '2027-03-29']))
        ->toBe([409, 'leave.request.over_balance', 'This is 6 days, but you have 5 days of casual leave left after your waiting requests.']);
    $f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-26']);

    // Nothing left: half a day is too much, and a negative balance shows as none left.
    expect(askRefusal($f, ['from_date' => '2027-03-29', 'to_date' => '2027-03-29', 'half_day' => true]))
        ->toBe([409, 'leave.request.over_balance', 'This is half a day, but you have 0 days of casual leave left after your waiting requests.']);
    ActsInSchool::signedIn($f->school, $f->admin);
    app(AdjustLeaveBalance::class)->handle($f->karmaStaff, LeaveLedgers::type(LeaveSystemKey::Medical), -9.5, 'Taken before the app');
    expect(askRefusal($f, ['type' => LeaveSystemKey::Medical, 'from_date' => '2027-04-01', 'to_date' => '2027-04-01']))
        ->toBe([409, 'leave.request.over_balance', 'This is 1 day, but you have half a day of medical leave left.']);

    $casual = LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Casual, 2027);
    expect([$casual->balance, $casual->waiting, $casual->available])->toBe([10.0, 10.0, 0.0]);
});

it('refuses an archived type with leave.type_unavailable', function (): void {
    $f = LeaveAsks::school();
    $paternity = LeaveLedgers::type(LeaveSystemKey::Paternity);
    ActsInSchool::signedIn($f->school, $f->admin);
    app(ArchiveLeaveType::class)->handle($paternity);

    // Archived, and with reversed dates too: the type is told first. An id of no type here is the same.
    foreach ([['type' => $paternity->id], ['type' => $paternity->id, 'from_date' => '2027-03-17', 'to_date' => '2027-03-15'], ['type' => (string) Str::uuid7()]] as $input) {
        expect(askRefusal($f, $input))->toBe([422, 'leave.type_unavailable', 'This leave type is not available. Choose another one.']);
    }
    expect(LeaveRequest::query()->count())->toBe(0);
});

it('needs a reason', function (): void {
    $f = LeaveAsks::school();

    foreach (['', '   ', null, str_repeat('a', 501)] as $reason) {
        expect(fn () => $f->ask($f->karma, ['reason' => $reason]))
            ->toThrow(fn (FieldError $e) => expect([$e->field, $e->message()])->toBe(['reason', 'Please give a short reason.']));
    }

    expect($f->ask($f->karma, ['reason' => str_repeat('a', 500)])->reason)->toHaveLength(500);
});

it('tells the principal and the school admin, never the requester', function (): void {
    $f = LeaveAsks::school();
    $request = $f->ask($f->karma, ['from_date' => '2027-03-12', 'to_date' => '2027-03-16']);

    expect(ChildLeaves::inbox($f->school, 'leave.request_submitted'))->toEqualCanonicalizing([
        ['staff', $f->principalStaff->id, 'Leave request', 'Karma Dorji asked for 3 days of casual leave, Fri 12 Mar to Tue 16 Mar.'],
        ['staff', $f->adminStaff->id, 'Leave request', 'Karma Dorji asked for 3 days of casual leave, Fri 12 Mar to Tue 16 Mar.'],
    ]);
    $row = inSchool($f->school, fn () => InboxNotification::query()->where('type', 'leave.request_submitted')->firstOrFail());
    expect([$row->target_kind, $row->target_id])->toBe(['leave.request', $request->id]);

    // A replay tells nobody again.
    $f->ask($f->karma, ['id' => $request->id]);
    expect(ChildLeaves::inbox($f->school, 'leave.request_submitted'))->toHaveCount(2);

    // The principal asking tells the school admin only.
    $f->ask($f->principal, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22', 'half_day' => true]);
    expect(array_slice(ChildLeaves::inbox($f->school, 'leave.request_submitted'), 2))->toBe([
        ['staff', $f->adminStaff->id, 'Leave request', 'Pema Choden asked for half a day of casual leave, Mon 22 Mar.'],
    ]);

    // The deciders: not-archived staff whose roles hold leave.request.decide, a custom role included, never one whose
    // school took the permission away.
    ActsInSchool::none();
    ActsInSchool::userWithRole($f->school, Role::Principal, 'sonam@example.com');
    $sonam = ActsInSchool::staffOf($f->school, 'sonam@example.com');
    inSchool($f->school, function () use ($f, $sonam): void {
        expect(app(LeaveDeciders::class)->staffIds())->toEqualCanonicalizing([$f->principalStaff->id, $f->adminStaff->id, $sonam->id]);

        $sonam->forceFill(['archived_at' => now()])->save();
        $vice = SchoolRole::factory()->create(['name' => 'Vice principal']);
        SchoolRolePermission::factory()->create(['role_id' => $vice->id, 'permission' => 'leave.request.decide', 'granted' => true]);
        $tshering = Staff::factory()->create();
        StaffRole::factory()->forRole($vice)->create(['staff_id' => $tshering->id]);
        // A custom role whose permission was taken away decides nothing.
        $clerk = SchoolRole::factory()->create(['name' => 'Clerk']);
        SchoolRolePermission::factory()->create(['role_id' => $clerk->id, 'permission' => 'leave.request.decide', 'granted' => false]);
        StaffRole::factory()->forRole($clerk)->create(['staff_id' => Staff::factory()->create()->id]);

        expect(app(LeaveDeciders::class)->staffIds())->toEqualCanonicalizing([$f->principalStaff->id, $f->adminStaff->id, $tshering->id])
            // Only those who can sign in here can decide in fact (review M7): Tshering has no login yet.
            ->and(app(LeaveDeciders::class)->whoCanSignIn())->toBe(collect([$f->principalStaff->id, $f->adminStaff->id])->sort()->values()->all());

        SchoolLogin::factory()->create(['subject_kind' => SubjectKind::Staff, 'guardian_id' => null, 'staff_id' => $tshering->id]);
        expect(app(LeaveDeciders::class)->whoCanSignIn())->toBe(collect([$f->principalStaff->id, $f->adminStaff->id, $tshering->id])->sort()->values()->all());
    });
});

it('lets the staff member cancel while waiting only', function (): void {
    $f = LeaveAsks::school();
    $request = $f->ask($f->karma);

    // Someone else's request is not found for them, though they hold the same permission.
    ActsInSchool::signedIn($f->school, $f->principal);
    expect(LeaveAsks::refusal(fn () => app(CancelLeave::class)->handle($request))[0])->toBe(404);

    ActsInSchool::signedIn($f->school, $f->karma);
    app(CancelLeave::class)->handle($request);
    $request->refresh();
    expect($request->status)->toBe(LeaveRequestStatus::Cancelled)
        ->and($request->cancelled_at?->toIso8601ZuluString())->toBe('2027-03-10T04:00:00Z')
        ->and(LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Casual, 2027)->available)->toBe(10.0)
        ->and(LeaveLedgerLine::query()->where('leave_request_id', $request->id)->exists())->toBeFalse();

    expect(LeaveAsks::refusal(fn () => app(CancelLeave::class)->handle($request)))
        ->toBe([409, 'leave.request.not_waiting', 'This leave was already decided or cancelled.']);

    $approved = $f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22']);
    $f->approve($f->principal, $approved);
    ActsInSchool::signedIn($f->school, $f->karma);
    expect(LeaveAsks::refusal(fn () => app(CancelLeave::class)->handle($approved))[1])->toBe('leave.request.not_waiting');
    expect($approved->refresh()->status)->toBe(LeaveRequestStatus::Approved);
});

it('lapses the days of a request cancelled after its leave year closed, ending that year at 0', function (): void {
    $f = LeaveAsks::school();

    // Asked in December for 13 and 14 December 2027; still waiting when 2028 opens.
    Carbon::setTestNow('2027-12-01 04:00:00');
    $request = $f->ask($f->karma, ['from_date' => '2027-12-13', 'to_date' => '2027-12-14']);
    Carbon::setTestNow('2028-01-03 04:00:00');
    LeaveLedgers::runDaily();

    // 2027's 8 free days lapsed when it closed; the 2 waiting stayed. Cancelled now, they lapse there too.
    expect(LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Casual, 2027)->balance)->toBe(2.0);
    ActsInSchool::signedIn($f->school, $f->karma);
    app(CancelLeave::class)->handle($request);

    $casual = LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Casual, 2027);
    expect([$casual->balance, $casual->waiting, $casual->lapsed])->toBe([0.0, 0.0, 10.0])
        ->and(LeaveLedgers::ledgerSum($f->karmaStaff, LeaveSystemKey::Casual, 2027))->toBe(0.0);
    $line = LeaveLedgerLine::query()->where('leave_request_id', $request->id)->sole();
    expect([$line->kind, $line->days, $line->leave_year])->toBe([LedgerKind::Lapse, -2.0, 2027]);
});

it('keeps the stored days when a holiday is added later', function (): void {
    $f = LeaveAsks::school();
    $request = $f->ask($f->karma);
    ChildLeaves::holiday($f->school, '2027-03-16');

    expect($request->refresh()->days)->toBe(3.0)
        ->and(LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Casual, 2027)->waiting)->toBe(3.0);
    // A new request over the same kind of days counts the calendar as it is now.
    expect($f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-24'])->days)->toBe(3.0);
});

it('refuses someone with no staff record here, and checks the permission', function (): void {
    $f = LeaveAsks::school();
    ActsInSchool::none();
    $parent = ActsInSchool::userWithRole($f->school, Role::Parent);
    ActsInSchool::signedIn($f->school, $parent);

    expect(LeaveAsks::refusal(fn () => app(AskLeave::class)->handle(['leave_type_id' => LeaveLedgers::type(LeaveSystemKey::Casual)->id])))
        ->toBe([403, 'leave.not_staff', 'Only a member of staff of this school can do this.']);
    expect(LeaveType::query()->count())->toBe(5);
});

it('takes calendar-day leave that falls wholly in the school break, which counts every day (T167)', function (): void {
    $f = LeaveAsks::school();

    // Thursday 16 December 2027 to Sunday 13 February 2028: no school day at all, 60 calendar days of maternity leave.
    $maternity = $f->ask($f->karma, ['type' => LeaveSystemKey::Maternity, 'from_date' => '2027-12-16', 'to_date' => '2028-02-13']);
    expect([$maternity->days, $maternity->leave_year])->toBe([60.0, 2027]);

    // A school-day type over the same days still has none to count.
    expect(askRefusal($f, ['type' => LeaveSystemKey::Medical, 'from_date' => '2027-12-16', 'to_date' => '2027-12-17']))
        ->toBe([422, 'leave.request.no_school_day', 'These dates fall on a weekend, a holiday or a break you do not work. They are not counted as leave.']);
    // A half day of calendar-day leave is still one school day (ruling T172): a Saturday is refused by the half day's rule.
    expect(askRefusal($f, ['type' => LeaveSystemKey::Maternity, 'from_date' => '2027-03-13', 'to_date' => '2027-03-13', 'half_day' => true]))
        ->toBe([422, 'leave.request.half_day_single_day', 'A half day must be a single working day.']);
});

it('names a joiner\'s first day as when their year opens, when that is after the next run (L4 review minor 4)', function (): void {
    $f = LeaveAsks::school(grant: false);
    // Karma joins on Monday 22 March, so Grant now on the 10th passes him by.
    inSchool($f->school, fn () => $f->karmaStaff->forceFill(['joined_on' => '2027-03-22'])->save());
    ActsInSchool::signedIn($f->school, $f->admin);
    LeaveLedgers::grantNow();

    expect(askRefusal($f, ['from_date' => '2027-03-24', 'to_date' => '2027-03-24']))
        ->toBe([409, 'leave.request.year_not_open', 'Leave for 2027 opens on 22 Mar 2027. Ask again from then.']);
});

it('throws year_not_open only through the one maker that fills its :detail (L4 review minor 1)', function (): void {
    // Its lang text is ":detail" alone (ruling T139): a thrower that forgot the detail would show the placeholder.
    expect(__('leave.request.year_not_open'))->toBe(':detail');

    // Every file under app/ naming the code, and how often: ProblemCodes declares it (its name and its text) and lists it, AskLeave makes it once.
    $named = [];
    /** @var iterable<SplFileInfo> $files */
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app'), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $code = (string) file_get_contents($file->getPathname());
        $count = substr_count($code, 'LEAVE_REQUEST_YEAR_NOT_OPEN') + substr_count($code, "'leave.request.year_not_open'");
        if ($count > 0) {
            $named[str_replace(base_path().'/', '', $file->getPathname())] = $count;
        }
    }
    ksort($named);
    expect($named)->toBe(['app/Modules/Leave/Actions/AskLeave.php' => 1, 'app/Platform/Http/ProblemCodes.php' => 3])
        ->and((string) file_get_contents(base_path('app/Modules/Leave/Actions/AskLeave.php')))
        ->toContain("new Problem(409, ProblemCodes::LEAVE_REQUEST_YEAR_NOT_OPEN, replace: ['detail' => \$detail]);");
});

it('tells year_not_open before too_long, and half_day_single_day before overlaps (L4 review minor 6)', function (): void {
    $f = LeaveAsks::school();

    // 400 days of maternity leave from 2028, not opened yet: the year is told first.
    expect(askRefusal($f, ['type' => LeaveSystemKey::Maternity, 'from_date' => '2028-01-05', 'to_date' => '2029-02-08'])[1])
        ->toBe('leave.request.year_not_open');

    // A half day over two days that also overlap a waiting request: the half day is told first.
    $f->ask($f->karma, ['from_date' => '2027-03-15', 'to_date' => '2027-03-17']);
    expect(askRefusal($f, ['from_date' => '2027-03-16', 'to_date' => '2027-03-17', 'half_day' => true])[1])
        ->toBe('leave.request.half_day_single_day');
});

it('shows a negative balance as 0 days left (L4 review minor 7)', function (): void {
    $f = LeaveAsks::school();
    // Medical leave taken past its 10 days (as no Action allows): -2 left.
    ActsInSchool::signedIn($f->school, $f->admin);
    LeaveLedgers::takeOverBalance(LeaveLedgers::waiting($f->karmaStaff, LeaveSystemKey::Medical, '2027-04-05', '2027-04-20', 12, 2027));
    expect(LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Medical, 2027)->available)->toBe(-2.0);

    expect(askRefusal($f, ['type' => LeaveSystemKey::Medical, 'from_date' => '2027-05-03', 'to_date' => '2027-05-03']))
        ->toBe([409, 'leave.request.over_balance', 'This is 1 day, but you have 0 days of medical leave left.']);
});

it('tells a type that starts next leave year apart from one that opens soon (review minor 1)', function (): void {
    $f = LeaveAsks::school();
    // A type added for next leave year only: the daily run never opens it this year, so no date is promised.
    ActsInSchool::signedIn($f->school, $f->admin);
    $study = app(SaveLeaveType::class)->handle(null, ['name' => 'Study leave', 'is_paid' => false, 'counting' => 'school_days', 'yearly_days' => '5', 'carries_forward' => false, 'effective_year' => 2028]);
    Carbon::setTestNow('2027-03-11 00:30:00');
    LeaveLedgers::runDaily();

    expect(askRefusal($f, ['type' => $study->id]))
        ->toBe([409, 'leave.request.year_not_open', 'This leave type starts in a later leave year.'])
        // For a day of next year it opens on that year's first day, as for any type.
        ->and(askRefusal($f, ['type' => $study->id, 'from_date' => '2028-02-16', 'to_date' => '2028-02-16']))
        ->toBe([409, 'leave.request.year_not_open', 'Leave for 2028 opens on 1 Jan 2028. Ask again from then.']);
});

it('refuses a first day before the staff member joined (review minor 10)', function (): void {
    $f = LeaveAsks::school();
    // Karma joined on Monday 1 March, after the year began: his year is opened (with a share), but January is not his.
    inSchool($f->school, fn () => $f->karmaStaff->forceFill(['joined_on' => '2027-03-01'])->save());
    $refused = [422, 'leave.request.outside_leave_year', 'Leave can be asked for this leave year or the next one only, and not for days before you joined. Choose other dates.'];

    expect(askRefusal($f, ['from_date' => '2027-02-26', 'to_date' => '2027-03-02']))->toBe($refused)
        ->and(LeaveRequest::query()->count())->toBe(0);
    // From the day he joined it is taken.
    expect($f->ask($f->karma, ['from_date' => '2027-03-01', 'to_date' => '2027-03-02'])->days)->toBe(2.0);
});

it('refuses a request nobody but the requester could approve, saving and telling nothing (owner decision D29)', function (): void {
    $f = LeaveAsks::school();
    $first = $f->ask($f->admin, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22']);

    // The principal is away for good: the school admin is the only one left who decides leave.
    inSchool($f->school, fn () => $f->principalStaff->forceFill(['archived_at' => now()])->save());
    $before = count(ChildLeaves::inbox($f->school, 'leave.request_submitted'));

    $refused = LeaveAsks::refusal(fn () => $f->ask($f->admin, ['from_date' => '2027-03-15', 'to_date' => '2027-03-15']));
    expect($refused)->toBe([409, 'leave.request.no_approver', 'Nobody else can approve your leave. Ask the office to add an approver.'])
        ->and(inSchool($f->school, fn (): int => LeaveRequest::query()->where('staff_id', $f->adminStaff->id)->count()))->toBe(1)
        ->and(ChildLeaves::inbox($f->school, 'leave.request_submitted'))->toHaveCount($before);

    // A stored request's retry answers it as it is; anyone else still has the school admin to decide for them.
    expect($f->ask($f->admin, ['id' => $first->id])->id)->toBe($first->id)
        ->and($f->ask($f->karma, ['from_date' => '2027-03-15', 'to_date' => '2027-03-15'])->status)->toBe(LeaveRequestStatus::Waiting);

    // A school whose roles took leave.request.decide away from everyone refuses every request.
    inSchool($f->school, function (): void {
        SchoolRolePermission::query()->where('permission', 'leave.request.decide')->update(['granted' => false]);
    });
    expect(LeaveAsks::refusal(fn () => $f->ask($f->karma, ['from_date' => '2027-03-16', 'to_date' => '2027-03-16']))[1])->toBe('leave.request.no_approver');

    // A custom role that decides, held by a staff member with no login yet: nobody could open the request, so it is
    // still refused (review M7, ruling L18, replacing L1). Once they can sign in here, they are an approver.
    $vice = inSchool($f->school, function (): Staff {
        $vice = SchoolRole::factory()->create(['name' => 'Vice principal']);
        SchoolRolePermission::factory()->create(['role_id' => $vice->id, 'permission' => 'leave.request.decide', 'granted' => true]);
        $staff = Staff::factory()->create();
        StaffRole::factory()->forRole($vice)->create(['staff_id' => $staff->id]);

        return $staff;
    });
    expect(LeaveAsks::refusal(fn () => $f->ask($f->karma, ['from_date' => '2027-03-16', 'to_date' => '2027-03-16']))[1])->toBe('leave.request.no_approver');
    inSchool($f->school, fn () => SchoolLogin::factory()->create(['subject_kind' => SubjectKind::Staff, 'guardian_id' => null, 'staff_id' => $vice->id]));
    expect($f->ask($f->karma, ['from_date' => '2027-03-16', 'to_date' => '2027-03-16'])->status)->toBe(LeaveRequestStatus::Waiting);
});
