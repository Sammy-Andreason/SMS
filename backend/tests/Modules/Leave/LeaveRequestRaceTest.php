<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\ApproveLeave;
use App\Modules\Leave\Actions\AskLeave;
use App\Modules\Leave\Actions\CancelLeave;
use App\Modules\Leave\Actions\CheckIn;
use App\Modules\Leave\Actions\GrantLeaveYear;
use App\Modules\Leave\Actions\MarkStaffDay;
use App\Modules\Leave\Actions\SaveLeaveType;
use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeavePolicyVersion;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\SchoolLogin;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\LeaveAsks;
use Tests\Support\LeaveLedgers;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

/*
 * Two requests of one staff member at the same moment (plan L4, Review Focus 2), on two real connections: the second
 * waits on the staff row lock (LeaveLedgerWriter::lock), then reads what the first committed. The clock is Wednesday
 * 10 March 2027; casual leave gives 10 days.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-03-10 04:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * Runs $race in a committed school: the 2027 academic year, one staff member (Karma) signed in as a facilitator,
 * leave year 2027 granted, and a second user who may decide (signed in by deciderAccess()). Pema Choden, a principal
 * with no login, is the staff record who could decide, so a request has an approver (owner decision D29) and asking
 * tells her inbox. Purges it all after.
 *
 * @param  Closure(School, Staff, User): void  $race
 */
function leaveRequestRace(Closure $race): void
{
    $school = null;
    $user = null;
    $decider = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        $user = User::factory()->create();
        $decider = User::factory()->create();
        app(CurrentSchool::class)->set($school);
        Auth::guard('web')->setUser($user);
        AcademicYear::factory()->current()->create(['name' => '2027', 'starts_on' => '2027-02-15', 'ends_on' => '2027-12-15']);
        $karma = Staff::factory()->create(['name' => 'Karma Dorji']);
        $pema = Staff::factory()->create(['name' => 'Pema Choden']);
        StaffRole::factory()->create(['staff_id' => $pema->id, 'role' => Role::Principal]);
        // Pema decides, so she can sign in (D29, review M7).
        SchoolLogin::factory()->create(['user_id' => $decider->id, 'subject_kind' => SubjectKind::Staff, 'guardian_id' => null, 'staff_id' => $pema->id]);

        app()->instance(AccessContext::class, new AccessContext($user->id, [Role::SchoolAdmin], null, [], null, app(PermissionRegistry::class)));
        app(GrantLeaveYear::class)->handle();
        app()->instance(AccessContext::class, new AccessContext($user->id, [Role::Facilitator], $karma->id, [], null, app(PermissionRegistry::class)));

        $race($school, $karma, $decider);
    } finally {
        app()->forgetInstance(AccessContext::class);
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        RaceConnection::close(null, fn () => null);
        if ($school instanceof School) {
            ActsInSchool::purgeAudit($school);
            ActsInSchool::purgeFacts($school, ['notifications', 'leave_ledger', 'leave_year_openings', 'leave_requests', 'leave_policy_versions', 'leave_types', 'staff_attendance_days', 'school_logins', 'staff', 'academic_years', 'school_settings']);
        }
        $user?->delete();
        $decider?->delete();
    }
}

/** @param  array<string, mixed>  $input */
function askInRace(array $input): LeaveRequest
{
    return app(AskLeave::class)->handle([
        'leave_type_id' => LeaveLedgers::type(LeaveSystemKey::Casual)->id,
        'reason' => 'A family wedding',
        ...$input,
    ]);
}

it('refuses the second of two simultaneous requests that together exceed the balance', function (): void {
    leaveRequestRace(function (School $school, Staff $karma): void {
        $casual = LeaveLedgers::type(LeaveSystemKey::Casual);

        // The other request, as AskLeave makes it: the staff row locked, then 6 days of casual leave waiting, held open.
        $holder = RaceHolder::start('leave_balance_race_holder', <<<'PHP'
            $pdo->prepare('select id from staff where id = ? for update')->execute([$c['staff']]);
            $pdo->prepare("insert into leave_requests (id, school_id, staff_id, leave_type_id, from_date, to_date, half_day, days, leave_year, reason, status, created_at, updated_at) values (?, ?, ?, ?, '2027-03-15', '2027-03-22', false, 6, 2027, 'Other', 'waiting', now(), now())")
                ->execute([$c['id'], $c['school'], $c['staff'], $c['type']]);
            echo 'asking';
            PHP, ['school' => $school->id, 'staff' => $karma->id, 'type' => $casual->id, 'id' => (string) Str::uuid7()]);

        // This one, 5 days on other dates, would fit alone (10 left) but not after the other's 6.
        $started = microtime(true);
        $refusal = LeaveAsks::refusal(fn () => askInRace(['from_date' => '2027-04-05', 'to_date' => '2027-04-09']));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('asking')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refusal)->toBe([409, 'leave.request.over_balance', 'This is 5 days, but you have 4 days of casual leave left after your waiting requests.'])
            ->and(LeaveRequest::query()->count())->toBe(1);
        $balance = LeaveLedgers::balance($karma, $casual, 2027);
        expect([$balance->balance, $balance->waiting, $balance->available])->toBe([10.0, 6.0, 4.0]);

        // 4 days fit.
        expect(askInRace(['from_date' => '2027-04-05', 'to_date' => '2027-04-08'])->days)->toBe(4.0)
            ->and(LeaveLedgers::balance($karma, $casual, 2027)->available)->toBe(0.0);
    });
});

it('refuses the second of two simultaneous overlapping requests at the exclusion constraint', function (): void {
    leaveRequestRace(function (School $school, Staff $karma): void {
        // A cancelled request on 15 and 16 March, committed. The other side turns it back to waiting (as a writer that
        // took no staff lock would) and holds that open: this ask's overlap check cannot see it, so its insert meets the
        // exclusion constraint, waits for the other side, and is refused once it commits.
        $cancelled = LeaveRequest::factory()->create([
            'staff_id' => $karma->id, 'leave_type_id' => LeaveLedgers::type(LeaveSystemKey::Medical)->id, 'from_date' => '2027-03-15', 'to_date' => '2027-03-16',
            'days' => 2, 'status' => LeaveRequestStatus::Cancelled, 'cancelled_at' => now(),
        ]);
        $holder = RaceHolder::start('leave_overlap_race_holder', <<<'PHP'
            $pdo->prepare("update leave_requests set status = 'waiting', cancelled_at = null where id = ?")->execute([$c['id']]);
            echo 'waiting again';
            PHP, ['school' => $school->id, 'id' => $cancelled->id]);

        $started = microtime(true);
        $refusal = LeaveAsks::refusal(fn () => askInRace(['from_date' => '2027-03-16', 'to_date' => '2027-03-17']));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('waiting again')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refusal)->toBe([409, 'leave.request.overlaps', 'You already have a waiting request for Mon 15 Mar to Tue 16 Mar.'])
            ->and(LeaveRequest::query()->where('status', LeaveRequestStatus::Waiting)->pluck('id')->all())->toBe([$cancelled->id]);
    });
});

/** Signs $user in as a principal with no staff record: the race's decider. */
function deciderAccess(User $user): void
{
    Auth::guard('web')->setUser($user);
    app()->instance(AccessContext::class, new AccessContext($user->id, [Role::Principal], null, [], null, app(PermissionRegistry::class)));
}

/** Signs $user in as Karma, the facilitator who asks. */
function karmaAccess(User $user, Staff $karma): void
{
    Auth::guard('web')->setUser($user);
    app()->instance(AccessContext::class, new AccessContext($user->id, [Role::Facilitator], $karma->id, [], null, app(PermissionRegistry::class)));
}

// CancelLeave and ApproveLeave both take the staff row lock first, then the request FOR UPDATE (T52).
it('serialises a cancel and an approval of the same request: one wins, the other is refused not_waiting, and no taken line stands on a cancelled request', function (): void {
    leaveRequestRace(function (School $school, Staff $karma, User $decider): void {
        $karmaUser = Auth::user() ?? throw new LogicException('Karma is not signed in.');
        $first = askInRace(['from_date' => '2027-03-15', 'to_date' => '2027-03-17']);
        $second = askInRace(['from_date' => '2027-03-22', 'to_date' => '2027-03-23']);

        // The cancel first: it holds the staff row and the request cancelled; the approval waits, then finds it cancelled.
        $holder = RaceHolder::start('leave_cancel_race_holder', <<<'PHP'
            $pdo->prepare('select id from staff where id = ? for update')->execute([$c['staff']]);
            $pdo->prepare("update leave_requests set status = 'cancelled', cancelled_at = now(), updated_at = now() where id = ?")->execute([$c['id']]);
            echo 'cancelling';
            PHP, ['school' => $school->id, 'staff' => $karma->id, 'id' => $first->id]);
        deciderAccess($decider);
        $started = microtime(true);
        $refusal = LeaveAsks::refusal(fn () => app(ApproveLeave::class)->handle($first, null));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('cancelling')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refusal)->toBe([409, 'leave.request.not_waiting', 'This leave was already decided or cancelled.'])
            ->and($first->refresh()->status)->toBe(LeaveRequestStatus::Cancelled)
            ->and(LeaveLedgerLine::query()->where('leave_request_id', $first->id)->exists())->toBeFalse();

        // The approval first: it holds the staff row with the taken line written and the request approved; the cancel
        // waits, then finds it decided.
        $holder = RaceHolder::start('leave_approve_race_holder', <<<'PHP'
            $pdo->prepare('select id from staff where id = ? for update')->execute([$c['staff']]);
            $pdo->prepare("insert into leave_ledger (id, school_id, staff_id, leave_type_id, leave_year, kind, days, leave_request_id, recorded_by_user_id, recorded_on, created_at, updated_at) values (?, ?, ?, ?, 2027, 'taken', -2, ?, ?, '2027-03-10', now(), now())")
                ->execute([$c['line'], $c['school'], $c['staff'], $c['type'], $c['id'], $c['decider']]);
            $pdo->prepare("update leave_requests set status = 'approved', decision = 'approved', decided_by_user_id = ?, decided_at = now(), updated_at = now() where id = ?")->execute([$c['decider'], $c['id']]);
            echo 'approving';
            PHP, ['school' => $school->id, 'staff' => $karma->id, 'type' => $second->leave_type_id, 'id' => $second->id, 'decider' => $decider->id, 'line' => (string) Str::uuid7()]);
        karmaAccess($karmaUser, $karma);
        $started = microtime(true);
        $refusal = LeaveAsks::refusal(fn () => app(CancelLeave::class)->handle($second));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('approving')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refusal)->toBe([409, 'leave.request.not_waiting', 'This leave was already decided or cancelled.'])
            ->and($second->refresh()->status)->toBe(LeaveRequestStatus::Approved)
            ->and(LeaveLedgerLine::query()->where('leave_request_id', $second->id)->pluck('days')->all())->toBe([-2.0])
            // Every taken line stands on an approved request.
            ->and(LeaveLedgerLine::query()->where('kind', 'taken')->whereHas('request', fn ($q) => $q->where('status', '!=', 'approved'))->exists())->toBeFalse();
    });
});

// The request's own FOR UPDATE, under the staff lock (LeaveLedgerWriter::lock): a writer of the request that took no
// staff lock is still waited for, and the decision or the cancel reads what it committed (L5 review).
it('waits for the request\'s own row lock in an approval and a cancel, then finds it no longer waiting', function (): void {
    leaveRequestRace(function (School $school, Staff $karma, User $decider): void {
        $karmaUser = Auth::user() ?? throw new LogicException('Karma is not signed in.');
        $first = askInRace(['from_date' => '2027-03-15', 'to_date' => '2027-03-17']);
        $second = askInRace(['from_date' => '2027-03-22', 'to_date' => '2027-03-23']);

        // The request cancelled on the other side, with no staff lock: only the request's row is held.
        $holder = RaceHolder::start('leave_request_lock_cancel_holder', <<<'PHP'
            $pdo->prepare("update leave_requests set status = 'cancelled', cancelled_at = now(), updated_at = now() where id = ?")->execute([$c['id']]);
            echo 'cancelling';
            PHP, ['school' => $school->id, 'id' => $first->id]);
        deciderAccess($decider);
        $refusal = LeaveAsks::refusal(fn () => app(ApproveLeave::class)->handle($first, null));

        expect($holder->output())->toBe('cancelling')
            ->and($refusal)->toBe([409, 'leave.request.not_waiting', 'This leave was already decided or cancelled.'])
            ->and($first->refresh()->status)->toBe(LeaveRequestStatus::Cancelled)
            ->and(LeaveLedgerLine::query()->where('leave_request_id', $first->id)->exists())->toBeFalse();

        // The request turned down on the other side, with no staff lock; the cancel finds it decided.
        $holder = RaceHolder::start('leave_request_lock_reject_holder', <<<'PHP'
            $pdo->prepare("update leave_requests set status = 'rejected', decision = 'rejected', decision_reason = 'No', decided_by_user_id = ?, decided_at = now(), updated_at = now() where id = ?")->execute([$c['decider'], $c['id']]);
            echo 'rejecting';
            PHP, ['school' => $school->id, 'id' => $second->id, 'decider' => $decider->id]);
        karmaAccess($karmaUser, $karma);
        $refusal = LeaveAsks::refusal(fn () => app(CancelLeave::class)->handle($second));

        expect($holder->output())->toBe('rejecting')
            ->and($refusal)->toBe([409, 'leave.request.not_waiting', 'This leave was already decided or cancelled.'])
            ->and($second->refresh()->status)->toBe(LeaveRequestStatus::Rejected);
    });
});

it('waits for the staff row in a check-in while an approval marks today as leave, then checks in present (review minor 4)', function (): void {
    leaveRequestRace(function (School $school, Staff $karma, User $decider): void {
        // The other side approves leave covering today, as ApproveLeave's markToday does: the staff row locked, then
        // today's day written as leave, held open.
        $holder = RaceHolder::start('leave_check_in_race_holder', <<<'PHP'
            $pdo->prepare('select id from staff where id = ? for update')->execute([$c['staff']]);
            $pdo->prepare("insert into staff_attendance_days (id, school_id, staff_id, date, status, source, marked_by_user_id, created_at, updated_at) values (?, ?, ?, '2027-03-10', 'leave', 'leave_approval', ?, now(), now())")
                ->execute([$c['id'], $c['school'], $c['staff'], $c['decider']]);
            echo 'marked';
            PHP, ['school' => $school->id, 'staff' => $karma->id, 'decider' => $decider->id, 'id' => (string) Str::uuid7()]);

        // The check-in waits for the staff row (without it, its insert would meet the unique key as a 500), then sees
        // the approval's mark and turns it to present (T31).
        $started = microtime(true);
        $day = app(CheckIn::class)->handle();
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('marked')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and([$day->status, $day->source])->toBe([StaffDayStatus::Present, StaffDaySource::CheckIn])
            ->and(StaffAttendanceDay::query()->where('staff_id', $karma->id)->sole()->status)->toBe(StaffDayStatus::Present);
    });
});

it('waits for the staff row in an office mark while a check-in writes today, then marks over it and keeps the time (T210)', function (): void {
    leaveRequestRace(function (School $school, Staff $karma, User $decider): void {
        // The other side checks Karma in, as CheckIn does: the staff row locked, then today's day written, held open.
        $holder = RaceHolder::start('leave_mark_race_holder', <<<'PHP'
            $pdo->prepare('select id from staff where id = ? for update')->execute([$c['staff']]);
            $pdo->prepare("insert into staff_attendance_days (id, school_id, staff_id, date, status, source, checked_in_at, created_at, updated_at) values (?, ?, ?, '2027-03-10', 'present', 'check_in', '2027-03-10 01:52:00+00', now(), now())")
                ->execute([$c['id'], $c['school'], $c['staff']]);
            echo 'checked in';
            PHP, ['school' => $school->id, 'staff' => $karma->id, 'id' => (string) Str::uuid7()]);

        // The office's mark waits for the staff row (without it, its insert would meet the unique key as a 500), then
        // sees the check-in and marks over it, keeping when she came in (T34).
        Auth::guard('web')->setUser($decider);
        app()->instance(AccessContext::class, new AccessContext($decider->id, [Role::SchoolAdmin], null, [], null, app(PermissionRegistry::class)));
        $started = microtime(true);
        $day = app(MarkStaffDay::class)->handle($karma, CarbonImmutable::parse('2027-03-10'), StaffDayStatus::Absent, shownPresent: true);
        $waited = microtime(true) - $started;

        $row = StaffAttendanceDay::query()->where('staff_id', $karma->id)->sole();
        expect($holder->output())->toBe('checked in')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and([$day->status, $day->source])->toBe([StaffDayStatus::Absent, StaffDaySource::Office])
            ->and([$row->status, $row->source, $row->marked_by_user_id, $row->checked_in_at?->toIso8601ZuluString()])
            ->toBe([StaffDayStatus::Absent, StaffDaySource::Office, $decider->id, '2027-03-10T01:52:00Z']);
    });
});

it('answers a save that meets a policy moved onto its year at the same moment with a refusal, not a 500 (Phase L rm1, T212)', function (): void {
    leaveRequestRace(function (School $school, Staff $karma, User $decider): void {
        $casual = LeaveLedgers::type(LeaveSystemKey::Casual);
        $later = LeavePolicyVersion::factory()->create(['leave_type_id' => $casual->id, 'effective_year' => 2029, 'yearly_days' => 10, 'carries_forward' => false]);

        // The other side moves the 2029 version onto 2028 without the start-month lock, held open: the save below
        // cannot see it, so its insert waits on the (type, year) index and then meets it.
        $holder = RaceHolder::start('leave_policy_race_holder', <<<'PHP'
            $pdo->prepare('update leave_policy_versions set effective_year = 2028 where id = ?')->execute([$c['version']]);
            echo 'moved';
            PHP, ['school' => $school->id, 'version' => $later->id]);

        Auth::guard('web')->setUser($decider);
        app()->instance(AccessContext::class, new AccessContext($decider->id, [Role::SchoolAdmin], null, [], null, app(PermissionRegistry::class)));
        $refused = refusedWith(fn () => app(SaveLeaveType::class)->handle($casual, [
            'name' => $casual->name, 'is_paid' => $casual->is_paid, 'counting' => $casual->counting->value,
            'yearly_days' => '12', 'carries_forward' => false, 'effective_year' => 2028,
        ]));

        expect($holder->output())->toBe('moved')
            ->and($refused)->toBe('effective_year|leave.policy.changed_meanwhile')
            ->and(LeavePolicyVersion::query()->where('leave_type_id', $casual->id)->where('effective_year', 2028)->sole()->yearly_days)->toBe(10.0);
    });
});

it('waits for a start change in progress, then refuses a save whose year was checked under the old start (Phase L rm1, T212)', function (): void {
    leaveRequestRace(function (School $school, Staff $karma, User $decider): void {
        $casual = LeaveLedgers::type(LeaveSystemKey::Casual);

        // The other side moves the start to July, as SaveLeaveYearStart does: the start-month lock alone, then the
        // setting, held open. The save below checked 2028 as "next year" under the January start it read first.
        $holder = RaceHolder::start('leave_start_race_holder', <<<'PHP'
            $pdo->prepare('select pg_advisory_xact_lock(hashtext(?))')->execute(['leave_year_start:'.$c['school']]);
            $pdo->prepare("insert into school_settings (id, school_id, key, value, created_at, updated_at) values (?, ?, 'leave.year_start_month', '7', now(), now())")
                ->execute([$c['id'], $c['school']]);
            echo 'moved';
            PHP, ['school' => $school->id, 'id' => (string) Str::uuid7()]);

        Auth::guard('web')->setUser($decider);
        app()->instance(AccessContext::class, new AccessContext($decider->id, [Role::SchoolAdmin], null, [], null, app(PermissionRegistry::class)));
        $started = microtime(true);
        $refused = refusedWith(fn () => app(SaveLeaveType::class)->handle($casual, [
            'name' => $casual->name, 'is_paid' => $casual->is_paid, 'counting' => $casual->counting->value,
            'yearly_days' => '12', 'carries_forward' => false, 'effective_year' => 2028,
        ]));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('moved')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refused)->toBe('effective_year|leave.policy.year_start_changed')
            ->and(LeavePolicyVersion::query()->where('leave_type_id', $casual->id)->where('effective_year', 2028)->exists())->toBeFalse();
    });
});
