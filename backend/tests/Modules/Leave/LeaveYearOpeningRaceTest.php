<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\GrantLeaveYear;
use App\Modules\Leave\Actions\SaveLeaveYearStart;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\Models\LeavePolicyVersion;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Modules\Leave\Support\StartingLeaveTypes;
use App\Modules\People\Models\Staff;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\LeaveLedgers;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

/*
 * The leave year opening against what changes under it (L2 review m2 and m6), on two real connections: a policy saved,
 * a type archived, and the leave year start changed at the same moment as Grant now. The clock is Wednesday 10 March
 * 2027 (leave year 2027, the January start); nothing is granted yet, the starting types are seeded.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-03-10 04:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * Runs $race in a committed school: the 2027 academic year, one staff member (Karma), the starting types seeded, a
 * school admin signed in, and nothing granted. Purges it all after.
 *
 * @param  Closure(School, Staff): void  $race
 */
function leaveOpeningRace(Closure $race): void
{
    $school = null;
    $user = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        $user = User::factory()->create();
        app(CurrentSchool::class)->set($school);
        Auth::guard('web')->setUser($user);
        app()->instance(AccessContext::class, new AccessContext($user->id, [Role::SchoolAdmin], null, [], null, app(PermissionRegistry::class)));
        AcademicYear::factory()->current()->create(['name' => '2027', 'starts_on' => '2027-02-15', 'ends_on' => '2027-12-15']);
        $karma = Staff::factory()->create(['name' => 'Karma Dorji']);
        app(StartingLeaveTypes::class)->seedIfNone();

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

it('waits for a type archived at the same moment, and then does not open it', function (): void {
    leaveOpeningRace(function (School $school, Staff $karma): void {
        $casual = LeaveLedgers::type(LeaveSystemKey::Casual);

        // Archived on the other side (its row held by the update), not committed yet when Grant now reads the types.
        $holder = RaceHolder::start('leave_type_archive_holder', <<<'PHP'
            $pdo->prepare("update leave_types set archived_at = now(), updated_at = now() where id = ?")->execute([$c['type']]);
            echo 'archiving';
            PHP, ['school' => $school->id, 'type' => $casual->id]);
        app(GrantLeaveYear::class)->handle();

        expect($holder->output())->toBe('archiving')
            ->and(LeaveYearOpening::query()->where('leave_type_id', $casual->id)->exists())->toBeFalse()
            ->and(LeaveYearOpening::query()->where('staff_id', $karma->id)->count())->toBe(4);
    });
});

it('waits for a policy changed at the same moment, and then grants its new days', function (): void {
    leaveOpeningRace(function (School $school, Staff $karma): void {
        $casual = LeaveLedgers::type(LeaveSystemKey::Casual);
        $version = LeavePolicyVersion::query()->where('leave_type_id', $casual->id)->sole();

        // 10 days made 12 on the other side, with no lock on the type: only the version's row is held.
        $holder = RaceHolder::start('leave_policy_change_holder', <<<'PHP'
            $pdo->prepare("update leave_policy_versions set yearly_days = 12, updated_at = now() where id = ?")->execute([$c['version']]);
            echo 'changing';
            PHP, ['school' => $school->id, 'version' => $version->id]);
        app(GrantLeaveYear::class)->handle();

        expect($holder->output())->toBe('changing')
            ->and(LeaveLedgers::balance($karma, $casual, 2027)->granted)->toBe(12.0)
            ->and($version->refresh()->used_at)->not->toBeNull();
    });
});

it('refuses a change of the leave year start made while a year is being opened', function (): void {
    leaveOpeningRace(function (School $school, Staff $karma): void {
        $casual = LeaveLedgers::type(LeaveSystemKey::Casual);
        $version = LeavePolicyVersion::query()->where('leave_type_id', $casual->id)->sole();

        // An opening in flight on the other side, holding the start still as OpenLeaveYear does.
        $holder = RaceHolder::start('leave_opening_in_flight_holder', <<<'PHP'
            $pdo->prepare("select pg_advisory_xact_lock_shared(hashtext(?))")->execute(['leave_year_start:'.$c['school']]);
            $pdo->prepare("insert into leave_year_openings (id, school_id, staff_id, leave_type_id, leave_year, policy_version_id, granted_days, carried_days, opened_at, created_at, updated_at) values (?, ?, ?, ?, 2027, ?, 10, 0, now(), now(), now())")
                ->execute([$c['id'], $c['school'], $c['staff'], $c['type'], $c['version']]);
            echo 'opening';
            PHP, ['school' => $school->id, 'staff' => $karma->id, 'type' => $casual->id, 'version' => $version->id, 'id' => (string) Str::uuid7()]);
        $refused = refusedWith(fn () => app(SaveLeaveYearStart::class)->handle(7));

        expect($holder->output())->toBe('opening')
            ->and($refused)->toBe('month|leave.year_start.opened')
            ->and(app(Settings::class)->fresh(LeavePolicies::START_MONTH)->int(LeavePolicies::START_MONTH))->toBe(1);
    });
});

it('refuses Grant now when the leave year start changes under it, and opens nothing on the old start', function (): void {
    leaveOpeningRace(function (School $school): void {
        // The start moved to July on the other side, holding the start alone as SaveLeaveYearStart does.
        $holder = RaceHolder::start('leave_year_start_change_holder', <<<'PHP'
            $pdo->prepare("select pg_advisory_xact_lock(hashtext(?))")->execute(['leave_year_start:'.$c['school']]);
            $pdo->prepare("insert into school_settings (id, school_id, key, value, created_at, updated_at) values (?, ?, 'leave.year_start_month', '7', now(), now())")
                ->execute([$c['id'], $c['school']]);
            echo 'moving';
            PHP, ['school' => $school->id, 'id' => (string) Str::uuid7()]);
        $refused = refusedWith(fn () => app(GrantLeaveYear::class)->handle());

        expect($holder->output())->toBe('moving')
            ->and($refused)->toBe('grant|leave.balances.year_start_changed')
            ->and(LeaveYearOpening::query()->exists())->toBeFalse();
    });
});
