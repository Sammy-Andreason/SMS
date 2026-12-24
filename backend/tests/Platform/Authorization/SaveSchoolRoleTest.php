<?php

declare(strict_types=1);

use App\Modules\Payables\Actions\ApproveBill;
use App\Modules\Payables\BillStatus;
use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Actions\DeleteSchoolRole;
use App\Platform\Authorization\Actions\SaveSchoolRole;
use App\Platform\Authorization\Contracts\RoleHolders;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\RoleRules;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

/**
 * @param  array<string, mixed>  $data
 */
function ssrSave(array $data, ?SchoolRole $role = null): SchoolRole
{
    return app(SaveSchoolRole::class)->handle($data, $role);
}

/** The built-in $role of the current school. */
function ssrBuiltIn(Role $role): SchoolRole
{
    return app(SchoolRoles::class)->builtIn($role);
}

/**
 * The stored decisions of $role: permission => granted, sorted by permission.
 *
 * @return array<string, bool>
 */
function ssrRows(SchoolRole $role): array
{
    /** @var array<string, bool> $rows */
    $rows = SchoolRolePermission::query()->where('role_id', $role->id)->orderBy('permission')->pluck('granted', 'permission')->all();

    return $rows;
}

/**
 * The current school's permissions_changed events, oldest first.
 *
 * @return list<AuditEvent>
 */
function ssrChanges(SchoolRole $role): array
{
    return array_values(AuditEvent::query()->where('action', SaveSchoolRole::AUDIT_ACTION)->where('subject_id', $role->id)->orderBy('occurred_at')->orderBy('id')->get()->all());
}

/** A user whose one staff record in $school holds $role alone, bound the real way. Call outside any school. */
function ssrHolderOf(School $school, SchoolRole $role): User
{
    $email = 'h'.Str::lower(Str::random(12)).'@example.com';
    inSchool($school, function () use ($email, $role): void {
        $staff = Staff::factory()->create(['email' => $email]);
        StaffRole::factory()->forRole($role)->create(['staff_id' => $staff->id]);
    });

    return app(IdentityBinder::class)->onVerified(identifierOf($email));
}

/**
 * A race on two real connections (RaceConnection, the other side a RaceHolder) in a committed school, with a school
 * admin's access bound (registry grants: no staff record or binding to purge). Removes everything it committed.
 *
 * @param  Closure(School, Closure(RaceHolder): RaceHolder): void  $race  given the school and a function that registers a
 *                                                                        holder, closed (waited for) before the purge
 */
function ssrRace(Closure $race): void
{
    $school = null;
    $user = null;
    $holders = [];

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        $user = User::factory()->create();
        app(CurrentSchool::class)->set($school);
        Auth::guard('web')->setUser($user);
        app()->instance(AccessContext::class, new AccessContext($user->id, [Role::SchoolAdmin], null, [], null, app(PermissionRegistry::class)));

        $race($school, function (RaceHolder $holder) use (&$holders): RaceHolder {
            $holders[] = $holder;

            return $holder;
        });
    } finally {
        foreach ($holders as $holder) {
            $holder->close();
        }
        app()->forgetInstance(AccessContext::class);
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        RaceConnection::close(null, fn () => null);
        if ($school instanceof School) {
            ActsInSchool::purgeAudit($school);
            // purgeRoles (first in purgeFacts) takes the staff_roles rows, then the staff can go.
            ActsInSchool::purgeFacts($school, ['staff', 'school_settings']);
        }
        $user?->delete();
    }
}

it('creates a custom role holding exactly the ticked permissions', function (): void {
    $school = School::factory()->create();
    ActsInSchool::setupAdmin($school);

    $role = ssrSave(['name' => '  Website editor ', 'description' => ' Keeps the school website ', 'permissions' => ['school.structure.view', 'people.student.view']]);

    // The ticks, with what every staff role holds (platform.files.download); nothing else, and no row taken away.
    expect($role->name)->toBe('Website editor')
        ->and($role->description)->toBe('Keeps the school website')
        ->and($role->built_in)->toBeNull()
        ->and($role->fresh()?->built_in)->toBeNull()
        ->and($role->grantedKeys())->toBe(['leave.request.create', 'people.student.view', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'school.structure.view', 'staff.attendance.check_in'])
        ->and(array_filter(ssrRows($role)))->toBe(['leave.request.create' => true, 'people.student.view' => true, 'platform.files.download' => true, 'platform.home.view' => true, 'platform.inbox.view' => true, 'school.calendar.view' => true, 'school.structure.view' => true, 'staff.attendance.check_in' => true]);

    // A together set ticked as its first permission is stored whole; what follows from it (approvals.view) too.
    $approver = ssrSave(['name' => 'Fee approver', 'permissions' => ['fees.concession.approve']]);
    expect($approver->grantedKeys())->toBe(['approvals.view', 'fees.cancellation.approve', 'fees.concession.approve', 'fees.deposit.approve', 'fees.refund.approve', 'fees.writeoff.approve', 'leave.request.create', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'staff.attendance.check_in']);
});

it('refuses anyone without school.roles.manage, support included', function (): void {
    $school = School::factory()->create();
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    ActsInSchool::setupAdmin($school);
    $custom = ssrSave(['name' => 'Website editor', 'permissions' => ['people.student.view']]);
    $before = ssrRows($custom);

    $attempts = function () use ($custom): void {
        expect(fn () => ssrSave(['name' => 'Editor', 'permissions' => []]))->toThrow(AuthorizationException::class)
            ->and(fn () => ssrSave(['name' => 'Editor', 'permissions' => []], $custom))->toThrow(AuthorizationException::class)
            ->and(fn () => app(DeleteSchoolRole::class)->handle($custom))->toThrow(AuthorizationException::class);
    };

    ActsInSchool::signedIn($school, $principal);
    $attempts();

    ActsInSchool::none();
    ActsInSchool::asSupport($school);
    $attempts();

    // No access bound at all: the console, a job.
    app()->forgetInstance(AccessContext::class);
    $attempts();

    expect(inSchool($school, fn (): int => SchoolRole::query()->count()))->toBe(6)
        ->and(inSchool($school, fn (): ?string => SchoolRole::query()->find($custom->id)?->name))->toBe('Website editor')
        ->and(inSchool($school, fn (): array => ssrRows($custom)))->toBe($before);
});

it('keeps the locked ticks on the school admin role whatever is sent', function (): void {
    $school = School::factory()->create();
    ActsInSchool::setupAdmin($school);
    $admin = ssrBuiltIn(Role::SchoolAdmin);

    $saved = ssrSave(['name' => $admin->name, 'permissions' => []], $admin);

    expect($saved->built_in)->toBe(Role::SchoolAdmin)
        ->and($saved->grantedKeys())->toBe(['leave.request.create', 'people.staff.manage', 'people.staff.view', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'school.roles.manage', 'staff.attendance.check_in'])
        ->and(app(RoleRules::class)->locked($saved))->toBe(['people.staff.manage', 'people.staff.view', 'school.roles.manage']);
});

it('refuses school.roles.manage on any other role and writes nothing', function (): void {
    $school = School::factory()->create();
    ActsInSchool::setupAdmin($school);
    $principal = ssrBuiltIn(Role::Principal);
    $before = ssrRows($principal);

    expect(refusedWith(fn () => ssrSave(['name' => 'Website editor', 'permissions' => ['people.student.view', PermissionRegistry::ROLES_MANAGE]])))->toBe('permissions|settings.roles.permission_invalid')
        ->and(refusedWith(fn () => ssrSave(['name' => 'Head of school', 'permissions' => [...app(RoleRules::class)->ticksOf($principal), PermissionRegistry::ROLES_MANAGE]], $principal)))->toBe('permissions|settings.roles.permission_invalid')
        ->and(SchoolRole::query()->count())->toBe(5)
        ->and($principal->fresh()?->name)->toBe($principal->name)
        ->and(ssrRows($principal))->toBe($before)
        ->and(AuditEvent::query()->where('action', 'like', 'platform.school_role%')->count())->toBe(0);
});

it('refuses app.children.view, a derived key and an unknown key', function (): void {
    $school = School::factory()->create();
    ActsInSchool::setupAdmin($school);

    // A parent's permission, a derived one, a together set's other member, every staff role's, an unknown key.
    foreach (['app.children.view', 'app.student.self', 'approvals.view', 'fees.reminder.schedule', 'fees.cancellation.approve', 'platform.files.download', 'newsletter.manage'] as $key) {
        expect(refusedWith(fn () => ssrSave(['name' => 'Website editor', 'permissions' => ['people.student.view', $key]])))->toBe('permissions|settings.roles.permission_invalid');
    }

    // Not a list of keys at all: refused, never read as "untick everything".
    foreach ([null, 'people.student.view', [['people.student.view']], [7]] as $permissions) {
        expect(refusedWith(fn () => ssrSave(['name' => 'Website editor', 'permissions' => $permissions])))->toBe('permissions|settings.roles.permission_invalid');
    }
    expect(refusedWith(fn () => ssrSave(['name' => 'Website editor'])))->toBe('permissions|settings.roles.permission_invalid')
        ->and(SchoolRole::query()->count())->toBe(5);
});

it('records a removed permission as taken away, not deleted', function (): void {
    $school = School::factory()->create();
    ActsInSchool::setupAdmin($school);
    $role = ssrSave(['name' => 'Website editor', 'permissions' => ['people.student.view', 'school.structure.view']]);

    $role = ssrSave(['name' => 'Website editor', 'permissions' => ['school.structure.view']], $role);
    expect(array_intersect_key(ssrRows($role), array_flip(['people.student.view', 'platform.files.download', 'school.structure.view'])))->toBe(['people.student.view' => false, 'platform.files.download' => true, 'school.structure.view' => true])
        ->and($role->grantedKeys())->toBe(['leave.request.create', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'school.structure.view', 'staff.attendance.check_in']);

    // Ticked again: the same row, granted again.
    $row = SchoolRolePermission::query()->where('role_id', $role->id)->where('permission', 'people.student.view')->sole();
    ssrSave(['name' => 'Website editor', 'permissions' => ['school.structure.view', 'people.student.view']], $role);
    expect(SchoolRolePermission::query()->where('role_id', $role->id)->where('permission', 'people.student.view')->sole()->id)->toBe($row->id)
        ->and(ssrRows($role)['people.student.view'])->toBeTrue();

    // A built-in role's untick is stored false too, so the sync never gives it back.
    $principal = ssrBuiltIn(Role::Principal);
    $ticks = array_values(array_diff(app(RoleRules::class)->ticksOf($principal), ['school.structure.view']));
    ssrSave(['name' => $principal->name, 'permissions' => $ticks], $principal);
    expect(ssrRows($principal)['school.structure.view'])->toBeFalse();
});

it('stores every offered tick a custom role leaves off as false, a together set as all its members (R29)', function (): void {
    $school = School::factory()->create();
    ActsInSchool::setupAdmin($school);
    $rules = app(RoleRules::class);

    $role = ssrSave(['name' => 'Website editor', 'permissions' => ['school.structure.view']]);

    $rows = ssrRows($role);
    $off = [];
    foreach ($rules->offeredKeys($role) as $tick) {
        foreach ($rules->togetherSets()[$tick] ?? [$tick] as $permission) {
            if ($permission !== 'school.structure.view') {
                $off[$permission] = false;
            }
        }
    }
    ksort($off);

    // Every tick left off is recorded false, the four Fees approvals each; not ticks (derived keys) get no row.
    expect(array_filter($rows, fn (bool $granted): bool => ! $granted))->toBe($off)
        ->and($rows)->toHaveKey('fees.refund.approve', false)
        ->and($rows)->not->toHaveKey('approvals.view')
        ->and($rows)->not->toHaveKey('fees.reminder.schedule')
        ->and($role->grantedKeys())->toBe(['leave.request.create', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'school.structure.view', 'staff.attendance.check_in'])
        // Nothing changed in what the role may do beyond its ticks, so the event names only those.
        ->and(ssrChanges($role)[0]->after)->toBe(['added' => ['leave.request.create', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'school.structure.view', 'staff.attendance.check_in'], 'removed' => []]);
});

it('audits the permissions added and removed in one event, with who did it', function (): void {
    $school = School::factory()->create();
    $admin = ActsInSchool::setupAdmin($school);
    $role = ssrSave(['name' => 'Website editor', 'permissions' => ['people.student.view']]);

    ssrSave(['name' => 'Website editor', 'permissions' => ['school.structure.view', 'school.class.manage']], $role);
    // Saved again unchanged: nothing to record.
    ssrSave(['name' => 'Website editor', 'permissions' => ['school.class.manage', 'school.structure.view']], $role);

    $events = ssrChanges($role);
    expect($events)->toHaveCount(2)
        ->and($events[0]->after)->toBe(['added' => ['leave.request.create', 'people.student.view', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'staff.attendance.check_in'], 'removed' => []])
        ->and($events[1]->after)->toBe(['added' => ['school.class.manage', 'school.structure.view'], 'removed' => ['people.student.view']])
        ->and($events[1]->actor_user_id)->toBe($admin->id)
        ->and($events[1]->subject_type)->toBe('platform.school_role')
        ->and(AuditEvent::query()->where('subject_id', $role->id)->where('action', 'platform.school_role.created')->count())->toBe(1);
});

it('renames a built-in role and keeps its built-in key', function (): void {
    $school = School::factory()->create();
    ActsInSchool::setupAdmin($school);
    $principal = ssrBuiltIn(Role::Principal);
    $before = $principal->grantedKeys();

    $saved = ssrSave(['name' => 'Head of school', 'description' => 'Leads the school', 'permissions' => app(RoleRules::class)->ticksOf($principal)], $principal);

    expect($saved->id)->toBe($principal->id)
        ->and($saved->name)->toBe('Head of school')
        ->and($principal->name)->toBe('Head of school')
        ->and($saved->fresh()?->built_in)->toBe(Role::Principal)
        ->and(ssrBuiltIn(Role::Principal)->id)->toBe($principal->id)
        ->and($saved->grantedKeys())->toBe($before)
        ->and(ssrChanges($principal))->toBe([])
        ->and(AuditEvent::query()->where('subject_id', $principal->id)->where('action', 'platform.school_role.updated')->sole()->after)->toBe(['name' => 'Head of school', 'description' => 'Leads the school']);
});

it('refuses a second role with the same name in another case', function (): void {
    $school = School::factory()->create();
    ActsInSchool::setupAdmin($school);
    $editor = ssrSave(['name' => 'Website editor', 'permissions' => []]);
    $admin = ssrBuiltIn(Role::SchoolAdmin);

    expect(refusedWith(fn () => ssrSave(['name' => ' WEBSITE EDITOR ', 'permissions' => []])))->toBe('name|settings.roles.name_taken')
        ->and(refusedWith(fn () => ssrSave(['name' => mb_strtoupper($admin->name), 'permissions' => []], $editor)))->toBe('name|settings.roles.name_taken')
        // Its own name in another case is no clash.
        ->and(ssrSave(['name' => 'Website Editor', 'permissions' => []], $editor)->name)->toBe('Website Editor')
        ->and(refusedWith(fn () => ssrSave(['name' => '   ', 'permissions' => []])))->toBe('name|settings.roles.name_required')
        ->and(refusedWith(fn () => ssrSave(['permissions' => []])))->toBe('name|settings.roles.name_required')
        ->and(refusedWith(fn () => ssrSave(['name' => str_repeat('a', 61), 'permissions' => []])))->toBe('name|settings.roles.name_required')
        ->and(ssrSave(['name' => str_repeat('a', 60), 'permissions' => []])->name)->toBe(str_repeat('a', 60))
        ->and(refusedWith(fn () => ssrSave(['name' => 'Librarian helper', 'description' => str_repeat('a', 201), 'permissions' => []])))->toBe('description|settings.roles.description_invalid')
        ->and(SchoolRole::query()->count())->toBe(7);
});

it('answers a name a racing save took first as taken', function (): void {
    ssrRace(function (School $school, Closure $held): void {
        // The other request saves "Website editor" and holds its transaction; this save's check cannot see it yet,
        // so its insert waits on the name index and then loses.
        $holder = $held(RaceHolder::start('roles_name_race_holder', <<<'PHP'
            $pdo->prepare("insert into school_roles (id, school_id, name, created_at, updated_at) values (?, ?, 'Website editor', now(), now())")->execute([$c['id'], $c['school']]);
            echo 'saving';
            PHP, ['school' => $school->id, 'id' => (string) Str::uuid7()]));

        $started = microtime(true);
        $refusal = refusedWith(fn () => ssrSave(['name' => 'website EDITOR', 'permissions' => ['people.student.view']]));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('saving')
            ->and($refusal)->toBe('name|settings.roles.name_taken')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and(SchoolRole::query()->whereNull('built_in')->pluck('name')->all())->toBe(['Website editor']);
    });
});

it('refuses deleting a built-in role, and a custom role still held by an archived staff member', function (): void {
    $school = School::factory()->create();
    ActsInSchool::setupAdmin($school);

    foreach (Role::cases() as $role) {
        if ($role->isStaff()) {
            expect(refusedWith(fn () => app(DeleteSchoolRole::class)->handle(ssrBuiltIn($role))))->toBe('role|settings.roles.delete_built_in');
        }
    }

    $custom = ssrSave(['name' => 'Website editor', 'permissions' => ['people.student.view']]);
    $other = ssrSave(['name' => 'Timetable keeper', 'permissions' => []]);
    $archived = Staff::factory()->create(['archived_at' => now()]);
    StaffRole::factory()->forRole($custom)->create(['staff_id' => $archived->id]);
    StaffRole::factory()->forRole($other)->create(['staff_id' => Staff::factory()->create()->id]);

    $holders = app(RoleHolders::class);
    expect(refusedWith(fn () => app(DeleteSchoolRole::class)->handle($custom)))->toBe('role|settings.roles.delete_held')
        ->and(SchoolRole::query()->find($custom->id))->not->toBeNull()
        ->and(array_filter(ssrRows($custom)))->toBe(['leave.request.create' => true, 'people.student.view' => true, 'platform.files.download' => true, 'platform.home.view' => true, 'platform.inbox.view' => true, 'school.calendar.view' => true, 'staff.attendance.check_in' => true])
        // The list counts active holders only; the delete counts the archived one too.
        ->and($holders->isHeld($custom->id))->toBeTrue()
        ->and($holders->activeCounts())->not->toHaveKey($custom->id)
        ->and($holders->activeCounts()[$other->id])->toBe(1)
        ->and($holders->activeCounts()[ssrBuiltIn(Role::SchoolAdmin)->id])->toBe(1)
        ->and($holders->isHeld(ssrBuiltIn(Role::Librarian)->id))->toBeFalse();
});

it('deletes an unheld custom role and its permission rows, audited', function (): void {
    $school = School::factory()->create();
    $admin = ActsInSchool::setupAdmin($school);
    $custom = ssrSave(['name' => 'Website editor', 'permissions' => ['people.student.view', 'school.structure.view']]);
    ssrSave(['name' => 'Website editor', 'permissions' => ['school.structure.view']], $custom);
    $rows = SchoolRolePermission::query()->where('role_id', $custom->id)->pluck('id')->all();

    // The role's row is locked before anything is read (a racing staff save then waits, or makes the delete wait).
    $locks = lockingSelects(fn () => app(DeleteSchoolRole::class)->handle($custom));

    $deleted = AuditEvent::query()->where('subject_id', $custom->id)->where('action', 'platform.school_role.deleted')->sole();
    expect(SchoolRole::query()->find($custom->id))->toBeNull()
        ->and(SchoolRolePermission::query()->where('role_id', $custom->id)->count())->toBe(0)
        // Every row goes, the false ones too (R29): one per offered tick, four more for the Fees approvals set, and
        // every staff role's six (platform.files.download, platform.home.view, platform.inbox.view, school.calendar.view,
        // staff.attendance.check_in, leave.request.create).
        ->and(count($rows))->toBe(count(app(RoleRules::class)->offeredKeys($custom)) + 10)
        ->and(AuditEvent::query()->whereIn('subject_id', $rows)->where('action', 'platform.school_role_permission.deleted')->count())->toBe(count($rows))
        ->and($deleted->actor_user_id)->toBe($admin->id)
        ->and($deleted->before['name'] ?? null)->toBe('Website editor')
        ->and(SchoolRole::query()->count())->toBe(5)
        ->and($locks)->toHaveCount(1)
        ->and($locks[0])->toContain('from "school_roles"');
});

it('answers a delete that loses the race to a staff save as held, and leaves both rows consistent', function (): void {
    ssrRace(function (School $school, Closure $held): void {
        $custom = ssrSave(['name' => 'Website editor', 'permissions' => ['people.student.view']]);
        $staff = app(SaveStaff::class)->handle(['name' => 'Pema Lhamo']);

        // The other request gives the role to Pema (its staff_roles insert holds the role row FOR KEY SHARE) and holds
        // its transaction; the delete's lock on the role waits for it, then finds the role held.
        $holder = $held(RaceHolder::start('roles_staff_save_holder', <<<'PHP'
            $pdo->prepare('insert into staff_roles (id, school_id, staff_id, role_id, created_at, updated_at) values (?, ?, ?, ?, now(), now())')->execute([$c['id'], $c['school'], $c['staff'], $c['role']]);
            echo 'saving';
            PHP, ['school' => $school->id, 'id' => (string) Str::uuid7(), 'staff' => $staff->id, 'role' => $custom->id]));

        $started = microtime(true);
        $refusal = refusedWith(fn () => app(DeleteSchoolRole::class)->handle($custom));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('saving')
            ->and($refusal)->toBe('role|settings.roles.delete_held')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and(SchoolRole::query()->find($custom->id))->not->toBeNull()
            ->and(array_filter(ssrRows($custom)))->toBe(['leave.request.create' => true, 'people.student.view' => true, 'platform.files.download' => true, 'platform.home.view' => true, 'platform.inbox.view' => true, 'school.calendar.view' => true, 'staff.attendance.check_in' => true])
            ->and(StaffRole::query()->where('role_id', $custom->id)->pluck('staff_id')->all())->toBe([$staff->id]);
    });
});

it('answers a staff save that loses the race to a role delete as role_invalid, with no staff_roles row left', function (): void {
    ssrRace(function (School $school, Closure $held): void {
        $custom = ssrSave(['name' => 'Website editor', 'permissions' => ['people.student.view']]);

        // The other request deletes the role (as DeleteSchoolRole would, having found it unheld) and holds its
        // transaction; this save finds the role, then its staff_roles insert waits on the foreign key and loses.
        $holder = $held(RaceHolder::start('roles_delete_holder', <<<'PHP'
            $pdo->prepare('select id from school_roles where id = ? for update')->execute([$c['role']]);
            $pdo->prepare('delete from school_role_permissions where role_id = ?')->execute([$c['role']]);
            $pdo->prepare('delete from school_roles where id = ?')->execute([$c['role']]);
            echo 'deleting';
            PHP, ['school' => $school->id, 'role' => $custom->id]));

        $started = microtime(true);
        $refusal = refusedWith(fn () => app(SaveStaff::class)->handle(['name' => 'Pema Lhamo', 'email' => Str::lower((string) Str::ulid()).'@example.com', 'roles' => [$custom->id]]));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('deleting')
            ->and($refusal)->toBe('roles|people.staff.role_invalid')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and(SchoolRole::query()->find($custom->id))->toBeNull()
            ->and(StaffRole::query()->count())->toBe(0)
            ->and(Staff::query()->count())->toBe(0);
    });
});

it('runs two saves of one role one after the other, both answered without a raw error', function (): void {
    ssrRace(function (School $school, Closure $held): void {
        // Made as a role saved before R29 would be: true rows only, so the other request has a row to insert.
        $custom = SchoolRole::factory()->create(['name' => 'Website editor']);
        foreach (['leave.request.create', 'people.student.view', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'staff.attendance.check_in'] as $permission) {
            SchoolRolePermission::factory()->create(['role_id' => $custom->id, 'permission' => $permission, 'granted' => true]);
        }

        // The other request saves the same role first: it locks the role, grants school.structure.view and renames
        // it, then holds. This save waits on the lock, then reads the rows as they are now: no duplicate row.
        $holder = $held(RaceHolder::start('roles_save_race_holder', <<<'PHP'
            $pdo->prepare('select id from school_roles where id = ? for update')->execute([$c['role']]);
            $pdo->prepare("insert into school_role_permissions (id, school_id, role_id, permission, granted, created_at, updated_at) values (?, ?, ?, 'school.structure.view', true, now(), now())")->execute([$c['id'], $c['school'], $c['role']]);
            $pdo->prepare("update school_roles set name = 'Web editor' where id = ?")->execute([$c['role']]);
            echo 'saving';
            PHP, ['school' => $school->id, 'role' => $custom->id, 'id' => (string) Str::uuid7()]));

        $started = microtime(true);
        $saved = ssrSave(['name' => 'Website editor', 'permissions' => ['people.student.view', 'school.structure.view', 'school.class.manage']], $custom);
        $waited = microtime(true) - $started;

        $changes = ssrChanges($custom);
        expect($holder->output())->toBe('saving')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($saved->name)->toBe('Website editor')
            ->and(array_filter(ssrRows($custom)))->toBe(['leave.request.create' => true, 'people.student.view' => true, 'platform.files.download' => true, 'platform.home.view' => true, 'platform.inbox.view' => true, 'school.calendar.view' => true, 'school.class.manage' => true, 'school.structure.view' => true, 'staff.attendance.check_in' => true])
            ->and(end($changes)->after ?? null)->toBe(['added' => ['school.class.manage'], 'removed' => []]);
    });
});

it('still stops the maker approving their own bill when one custom role holds both sides', function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');

    try {
        [$school] = Bills::books();
        $druk = Bills::supplier();
        ActsInSchool::none();
        ActsInSchool::setupAdmin($school);
        $both = ssrSave(['name' => 'Bursar', 'permissions' => ['payables.bill.manage', 'payables.bill.approve']]);
        expect(app(RoleRules::class)->moneyPairsHeld($both->grantedKeys()))->toContain(['maker' => 'payables.bill.manage', 'approver' => 'payables.bill.approve']);
        ActsInSchool::none();

        $bursar = ssrHolderOf($school, $both);
        $access = ActsInSchool::signedIn($school, $bursar);
        $bill = Bills::submitted($druk, 25_000);

        expect($access->can('payables.bill.manage') && $access->can('payables.bill.approve'))->toBeTrue()
            ->and($bill->status)->toBe(BillStatus::Submitted)
            ->and(refusedWith(fn () => app(ApproveBill::class)->handle($bill)))->toBe('decision|'.ApprovalRefused::MAKER)
            ->and($bill->fresh()?->status)->toBe(BillStatus::Submitted);
    } finally {
        Carbon::setTestNow();
    }
});

it('takes effect on the holder\'s next request', function (): void {
    $school = School::factory()->create();
    $admin = ActsInSchool::setupAdmin($school);
    $role = ssrSave(['name' => 'Website editor', 'permissions' => ['people.student.view']]);
    ActsInSchool::none();
    $holder = ssrHolderOf($school, $role);

    expect(ActsInSchool::signedIn($school, $holder)->can('people.student.view'))->toBeTrue();

    ActsInSchool::signedIn($school, $admin);
    ssrSave(['name' => 'Website editor', 'permissions' => []], $role);

    $next = ActsInSchool::signedIn($school, $holder);
    expect($next->can('people.student.view'))->toBeFalse()
        ->and($next->can('platform.files.download'))->toBeTrue()
        ->and($next->isStaff())->toBeTrue();
});

it('answers a save or delete naming another school\'s role as gone, and changes nothing there', function (): void {
    $other = School::factory()->create();
    $foreign = inSchool($other, function (): SchoolRole {
        $role = SchoolRole::factory()->create(['name' => 'Their editor']);
        SchoolRolePermission::factory()->create(['role_id' => $role->id, 'permission' => 'people.student.view']);

        return $role;
    });
    $school = School::factory()->create();
    ActsInSchool::setupAdmin($school);

    expect(refusedWith(fn () => ssrSave(['name' => 'Taken over', 'permissions' => ['school.structure.view']], $foreign)))->toBe('role|settings.roles.gone')
        ->and(refusedWith(fn () => app(DeleteSchoolRole::class)->handle($foreign)))->toBe('role|settings.roles.gone')
        ->and(inSchool($other, fn (): ?string => SchoolRole::query()->find($foreign->id)?->name))->toBe('Their editor')
        ->and(inSchool($other, fn (): array => ssrRows($foreign)))->toBe(['people.student.view' => true])
        ->and(SchoolRole::query()->count())->toBe(5)
        ->and(AuditEvent::query()->where('action', 'like', 'platform.school_role%')->count())->toBe(0);
});

it('refuses a save made on grants that changed since they were read, and writes nothing', function (): void {
    $school = School::factory()->create();
    ActsInSchool::setupAdmin($school);
    $custom = ssrSave(['name' => 'Website editor', 'permissions' => ['people.student.view']]);
    // The form read the role here; then another admin (or a deploy's sync) changed what it may do.
    $read = $custom->grantedKeys();
    ssrSave(['name' => 'Website editor', 'permissions' => ['people.student.view', 'school.structure.view']], $custom);
    $rows = ssrRows($custom);

    expect(refusedWith(fn () => ssrSave(['name' => 'Web editor', 'permissions' => ['people.student.view'], 'held' => $read], $custom)))->toBe('permissions|settings.roles.changed')
        ->and(ssrRows($custom))->toBe($rows)
        ->and($custom->fresh()?->name)->toBe('Website editor');

    // Read again, the save goes through; with no `held` sent (a caller other than the form) nothing is compared.
    expect(ssrSave(['name' => 'Web editor', 'permissions' => ['people.student.view'], 'held' => $custom->grantedKeys()], $custom)->grantedKeys())->toBe(['leave.request.create', 'people.student.view', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'staff.attendance.check_in'])
        ->and(ssrSave(['name' => 'Web editor', 'permissions' => ['school.structure.view']], $custom)->grantedKeys())->toBe(['leave.request.create', 'platform.files.download', 'platform.home.view', 'platform.inbox.view', 'school.calendar.view', 'school.structure.view', 'staff.attendance.check_in'])
        // A held list that is no list of keys is refused as the ticks are.
        ->and(refusedWith(fn () => ssrSave(['name' => 'Web editor', 'permissions' => [], 'held' => 'x'], $custom)))->toBe('permissions|settings.roles.changed')
        ->and(refusedWith(fn () => ssrSave(['name' => 'Web editor', 'permissions' => [], 'held' => ['platform.files.download', 7]], $custom)))->toBe('permissions|settings.roles.changed')
        ->and(refusedWith(fn () => ssrSave(['name' => 'Web editor', 'permissions' => [], 'held' => ['a' => 'platform.files.download']], $custom)))->toBe('permissions|settings.roles.changed');
});

it('answers a save or delete of a role deleted a moment before as gone', function (): void {
    $school = School::factory()->create();
    ActsInSchool::setupAdmin($school);
    $custom = ssrSave(['name' => 'Website editor', 'permissions' => ['people.student.view']]);
    $stale = SchoolRole::query()->findOrFail($custom->id);
    app(DeleteSchoolRole::class)->handle($custom);

    expect(refusedWith(fn () => ssrSave(['name' => 'Website editor', 'permissions' => ['school.structure.view']], $stale)))->toBe('role|settings.roles.gone')
        ->and(refusedWith(fn () => app(DeleteSchoolRole::class)->handle($stale)))->toBe('role|settings.roles.gone')
        ->and(SchoolRole::query()->find($custom->id))->toBeNull()
        ->and(SchoolRolePermission::query()->where('role_id', $custom->id)->count())->toBe(0);
});

it('keeps the description when none is sent, and clears it when a blank one is', function (): void {
    $school = School::factory()->create();
    ActsInSchool::setupAdmin($school);
    $custom = ssrSave(['name' => 'Website editor', 'description' => 'Keeps the website', 'permissions' => []]);

    expect(ssrSave(['name' => 'Web editor', 'permissions' => []], $custom)->fresh()?->description)->toBe('Keeps the website')
        ->and(ssrSave(['name' => 'Web editor', 'description' => '  ', 'permissions' => []], $custom)->fresh()?->description)->toBeNull()
        ->and(ssrSave(['name' => 'Web editor', 'description' => 'Back', 'permissions' => []], $custom)->fresh()?->description)->toBe('Back')
        ->and(ssrSave(['name' => 'Web editor', 'description' => null, 'permissions' => []], $custom)->fresh()?->description)->toBeNull();
});

it('judges the ticks on the role as stored, not on the copy the caller loaded', function (): void {
    $school = School::factory()->create();
    ActsInSchool::setupAdmin($school);
    $custom = ssrSave(['name' => 'Website editor', 'permissions' => ['people.student.view']]);

    // A copy that claims, in memory only, to be the school admin: the admin's own tick is still refused.
    $copy = SchoolRole::query()->findOrFail($custom->id);
    $copy->built_in = Role::SchoolAdmin;

    expect(refusedWith(fn () => ssrSave(['name' => 'Website editor', 'permissions' => [PermissionRegistry::ROLES_MANAGE]], $copy)))->toBe('permissions|settings.roles.permission_invalid')
        ->and(array_filter(ssrRows($custom)))->toBe(['leave.request.create' => true, 'people.student.view' => true, 'platform.files.download' => true, 'platform.home.view' => true, 'platform.inbox.view' => true, 'school.calendar.view' => true, 'staff.attendance.check_in' => true]);
});

it('locks a role it saves without blocking a staff save that gives the role', function (): void {
    $school = School::factory()->create();
    ActsInSchool::setupAdmin($school);
    $custom = ssrSave(['name' => 'Website editor', 'permissions' => []]);

    $locks = lockingSelects(fn () => ssrSave(['name' => 'Web editor', 'permissions' => ['people.student.view']], $custom));

    expect($locks)->toHaveCount(1)
        ->and($locks[0])->toContain('from "school_roles"')
        ->and($locks[0])->toContain('for no key update');
});
