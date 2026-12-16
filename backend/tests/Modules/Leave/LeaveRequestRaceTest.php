<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\AskLeave;
use App\Modules\Leave\Actions\GrantLeaveYear;
use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\People\Models\Staff;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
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
 * leave year 2027 granted. No one decides leave there, so asking tells nobody. Purges it all after.
 *
 * @param  Closure(School, Staff): void  $race
 */
function leaveRequestRace(Closure $race): void
{
    $school = null;
    $user = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        $user = User::factory()->create();
        app(CurrentSchool::class)->set($school);
        Auth::guard('web')->setUser($user);
        AcademicYear::factory()->current()->create(['name' => '2027', 'starts_on' => '2027-02-15', 'ends_on' => '2027-12-15']);
        $karma = Staff::factory()->create(['name' => 'Karma Dorji']);

        app()->instance(AccessContext::class, new AccessContext($user->id, [Role::SchoolAdmin], null, [], null, app(PermissionRegistry::class)));
        app(GrantLeaveYear::class)->handle();
        app()->instance(AccessContext::class, new AccessContext($user->id, [Role::Facilitator], $karma->id, [], null, app(PermissionRegistry::class)));

        $race($school, $karma);
    } finally {
        app()->forgetInstance(AccessContext::class);
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        RaceConnection::close(null, fn () => null);
        if ($school instanceof School) {
            ActsInSchool::purgeAudit($school);
            ActsInSchool::purgeFacts($school, ['leave_ledger', 'leave_year_openings', 'leave_requests', 'leave_policy_versions', 'leave_types', 'staff', 'academic_years', 'school_settings']);
        }
        $user?->delete();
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

// L5 turns this on once ApproveLeave exists (T52): CancelLeave and ApproveLeave both take the staff row lock first,
// then the request FOR UPDATE.
it('serialises a cancel and an approval of the same request: one wins, the other is refused not_waiting, and no taken line stands on a cancelled request')->todo();
