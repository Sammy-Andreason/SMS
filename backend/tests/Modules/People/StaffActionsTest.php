<?php

declare(strict_types=1);

use App\Modules\People\Actions\ArchiveStaff;
use App\Modules\People\Actions\RestoreStaff;
use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Modules\People\Owner\CreateFirstAdmin;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Models\User;
use App\Platform\Modules\ModuleList;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;

/**
 * @param  array<string, mixed>  $data
 */
function saveStaff(School $school, array $data, ?Staff $staff = null): Staff
{
    // Whoever holds a role needs an email (SmsSwitch): a new record with a role and none given gets one of its own.
    if ($staff === null && ($data['roles'] ?? []) !== [] && ! array_key_exists('email', $data)) {
        $data['email'] = Str::lower((string) Str::ulid()).'@example.com';
    }

    return inSchool($school, fn (): Staff => app(SaveStaff::class)->handle($data, $staff));
}

/** @return list<string> */
function staffRoles(School $school, Staff $staff): array
{
    return inSchool($school, fn (): array => array_values(StaffRole::query()->where('staff_id', $staff->id)->orderBy('role')->get()
        ->map(fn (StaffRole $row): string => $row->role->value ?? 'custom')->all()));
}

function fieldErrorOf(callable $callback): ?FieldError
{
    try {
        $callback();
    } catch (FieldError $e) {
        return $e;
    }

    return null;
}

it('saves a staff member with facilitator and librarian roles', function (): void {
    [$a] = twoSchools();

    $staff = saveStaff($a, [
        'name' => 'Karma Wangchuk', 'email' => '  Karma@Example.COM ', 'phone' => '17 12 34 56',
        'staff_no' => 'T-001', 'joined_on' => '2026-02-01', 'roles' => ['facilitator', Role::Librarian],
    ]);

    $stored = inSchool($a, fn (): ?Staff => Staff::query()->find($staff->id));
    expect($stored?->name)->toBe('Karma Wangchuk')
        ->and($stored?->email)->toBe('karma@example.com')
        ->and($stored?->phone)->toBe('+97517123456')
        ->and($stored?->staff_no)->toBe('T-001')
        ->and($stored?->joined_on?->toDateString())->toBe('2026-02-01')
        ->and($stored?->school_id)->toBe($a->id)
        ->and(staffRoles($a, $staff))->toBe(['facilitator', 'librarian']);

    // A second save syncs: librarian goes, principal comes, facilitator stays (same row).
    $facilitatorRow = inSchool($a, fn () => StaffRole::query()->where('role', Role::Facilitator)->value('id'));
    saveStaff($a, ['name' => 'Karma Wangchuk', 'roles' => ['principal', 'facilitator']], $staff);
    expect(staffRoles($a, $staff))->toBe(['facilitator', 'principal'])
        ->and(inSchool($a, fn () => StaffRole::query()->where('role', Role::Facilitator)->value('id')))->toBe($facilitatorRow);
});

it('refuses an unparseable phone, a bad email, a missing name, a non-staff role and a taken staff number', function (): void {
    [$a] = twoSchools();
    saveStaff($a, ['name' => 'First', 'staff_no' => 'T-001', 'roles' => []]);

    $cases = [
        'phone' => ['name' => 'X', 'phone' => '12345', 'roles' => []],
        'email' => ['name' => 'X', 'email' => 'not-an-email', 'roles' => []],
        'name' => ['name' => '  ', 'roles' => []],
        'roles' => ['name' => 'X', 'roles' => ['parent']],
        'staff_no' => ['name' => 'X', 'staff_no' => 'T-001', 'roles' => []],
    ];

    foreach ($cases as $field => $data) {
        $error = fieldErrorOf(fn () => saveStaff($a, $data));
        expect($error?->field)->toBe($field)
            ->and(__($error->messageKey ?? ''))->not->toBe($error?->messageKey);
    }

    expect(fieldErrorOf(fn () => saveStaff($a, ['name' => 'X', 'roles' => ['headmaster']]))?->field)->toBe('roles');
    expect(inSchool($a, fn (): int => Staff::query()->count()))->toBe(1);
});

it('binds an existing verified login when the staff email is already proven', function (): void {
    [$a, $b] = twoSchools();
    saveStaff($a, ['name' => 'Sonam', 'email' => 'sonam@example.com', 'roles' => ['facilitator']]);
    $user = app(IdentityBinder::class)->onVerified(identifierOf('sonam@example.com'));

    // School B adds the same facilitator: the proven email binds there at once, to the same user.
    $inB = saveStaff($b, ['name' => 'Sonam D.', 'email' => 'SONAM@example.com ', 'roles' => ['facilitator']]);

    expect(bindingsIn($b))->toBe([['user_id' => $user->id, 'kind' => 'staff', 'subject_id' => $inB->id, 'matched_on' => 'email']])
        ->and(bindingsIn($a))->toHaveCount(1)
        ->and(bindingsIn($a)[0]['user_id'])->toBe($user->id);

    // Changing the email away unbinds in B (and only B).
    saveStaff($b, ['name' => 'Sonam D.', 'email' => 'sonam.d@example.com', 'roles' => ['facilitator']], $inB);
    expect(bindingsIn($b))->toBe([])->and(bindingsIn($a))->toHaveCount(1);
});

it('refuses to remove the last school admin', function (): void {
    [$a] = twoSchools();
    $first = saveStaff($a, ['name' => 'Admin One', 'roles' => ['school_admin']]);

    $error = fieldErrorOf(fn () => saveStaff($a, ['name' => 'Admin One', 'roles' => ['facilitator']], $first));
    expect($error?->field)->toBe('roles')
        ->and($error?->messageKey)->toBe('people.staff.last_admin')
        ->and(__('people.staff.last_admin'))->not->toBe('people.staff.last_admin')
        ->and(staffRoles($a, $first))->toBe(['school_admin']);

    $error = fieldErrorOf(fn () => inSchool($a, fn () => app(ArchiveStaff::class)->handle($first)));
    expect($error?->messageKey)->toBe('people.staff.last_admin')
        ->and(inSchool($a, fn () => Staff::query()->find($first->id)?->archived_at))->toBeNull();

    // With a second admin, the first can be demoted; then the second is the last one.
    $second = saveStaff($a, ['name' => 'Admin Two', 'roles' => ['school_admin']]);
    saveStaff($a, ['name' => 'Admin One', 'roles' => ['facilitator']], $first);
    expect(staffRoles($a, $first))->toBe(['facilitator'])
        ->and(fieldErrorOf(fn () => saveStaff($a, ['name' => 'Admin Two', 'roles' => []], $second))?->messageKey)->toBe('people.staff.last_admin');

    // An archived admin does not count as a remaining one.
    $third = saveStaff($a, ['name' => 'Admin Three', 'roles' => ['school_admin']]);
    inSchool($a, fn () => app(ArchiveStaff::class)->handle($third));
    expect(fieldErrorOf(fn () => inSchool($a, fn () => app(ArchiveStaff::class)->handle($second)))?->messageKey)->toBe('people.staff.last_admin');

    // Adding non-admin staff to a school with no admin at all is not "removing" one.
    [, $b] = twoSchools();
    expect(saveStaff($b, ['name' => 'First Facilitator', 'roles' => ['facilitator']])->exists)->toBeTrue();
});

it('locks the school\'s admin rows before counting them', function (): void {
    [$a] = twoSchools();
    $first = saveStaff($a, ['name' => 'Admin One', 'roles' => ['school_admin']]);
    saveStaff($a, ['name' => 'Admin Two', 'roles' => ['school_admin']]);

    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    saveStaff($a, ['name' => 'Admin One', 'roles' => []], $first);

    $locks = array_values(array_filter($sql, fn (string $q): bool => str_contains($q, 'staff_roles') && str_contains($q, 'for update')));
    expect($locks)->toHaveCount(1);
});

it('archives a staff member, removes the binding and refuses the old token on the next request', function (): void {
    Mail::fake();
    fakeSmsInstall();
    app(LoginCodeService::class)->generateCodeUsing(fn (): string => '123456');
    Route::middleware(['api', 'auth:sanctum', 'school'])->get('api/v1/schools/{school}/staff-probe', fn (): string => 'in');

    [$a] = twoSchools();
    $staff = saveStaff($a, ['name' => 'Pema', 'email' => 'pema@example.com', 'roles' => ['facilitator']]);
    $token = apiSignIn('pema@example.com', (string) Str::uuid());
    expect(bindingsIn($a))->toHaveCount(1);
    http()->withToken($token)->getJson("/api/v1/schools/{$a->id}/staff-probe")->assertOk();

    $archived = inSchool($a, fn (): Staff => app(ArchiveStaff::class)->handle($staff));

    expect($archived->archived_at)->not->toBeNull()
        ->and(bindingsIn($a))->toBe([]);
    http()->withToken($token)->getJson("/api/v1/schools/{$a->id}/staff-probe")
        ->assertStatus(403)
        ->assertJsonPath('code', 'school.forbidden');
});

/*
 * The two-connection race. The test's own transaction wrapper would hide one connection's work from the
 * other, so this test commits real rows on two extra connections (race_a, race_b, copies of the default
 * connection, so they point at this process's database) and deletes them again at the end.
 */
it('lets only one of two concurrent admin removals succeed', function (string $firstRemoval): void {
    $original = DB::getDefaultConnection();
    $config = config("database.connections.{$original}");
    config(['database.connections.race_a' => $config, 'database.connections.race_b' => $config]);
    $current = app(CurrentSchool::class);
    $use = function (string $connection, ?School $school = null) use ($current): void {
        DB::setDefaultConnection($connection);
        if ($school !== null) {
            $current->set($school);
        }
    };
    $school = null;

    try {
        $use('race_a');
        // The race connections have no wrapping transaction, so their baseline is 0.
        Transactions::useTestBaseline(0);
        $school = School::factory()->create();
        $current->set($school);
        $first = app(SaveStaff::class)->handle(['name' => 'Admin One', 'email' => Str::lower((string) Str::ulid()).'@example.com', 'roles' => ['school_admin']]);
        $second = app(SaveStaff::class)->handle(['name' => 'Admin Two', 'email' => Str::lower((string) Str::ulid()).'@example.com', 'roles' => ['school_admin']]);

        // Connection A removes the first admin (demotes or archives) and keeps its transaction open. Archiving
        // leaves the admin's staff_roles row as it is, so only a fresh count after the lock sees it.
        DB::connection('race_a')->beginTransaction();
        if ($firstRemoval === 'archive') {
            app(ArchiveStaff::class)->handle($first);
        } else {
            app(SaveStaff::class)->handle(['name' => 'Admin One', 'roles' => ['facilitator']], $first);
        }

        // Connection B tries to demote the second at the same time: it must wait for A's lock.
        $use('race_b', $school);
        DB::connection('race_b')->statement("set lock_timeout = '300ms'");
        expect(fn () => app(SaveStaff::class)->handle(['name' => 'Admin Two', 'roles' => ['facilitator']], $second))
            ->toThrow(QueryException::class, 'lock timeout');

        // A commits; B tries again and now sees there would be no admin left.
        $current->clear();
        $use('race_a');
        DB::connection('race_a')->commit();
        $use('race_b', $school);
        $error = fieldErrorOf(fn () => app(SaveStaff::class)->handle(['name' => 'Admin Two', 'roles' => ['facilitator']], $second));
        expect($error?->messageKey)->toBe('people.staff.last_admin')
            ->and(StaffRole::query()->where('role', Role::SchoolAdmin)->whereHas('staff', fn ($q) => $q->whereNull('archived_at'))->pluck('staff_id')->all())
            ->toBe([$second->id]);
    } finally {
        foreach (['race_a', 'race_b'] as $connection) {
            while (DB::connection($connection)->transactionLevel() > 0) {
                DB::connection($connection)->rollBack();
            }
        }
        if ($school instanceof School) {
            $use('race_a');
            StaffRole::query()->delete();
            ActsInSchool::purgeBreakSwitches($school);
            Staff::query()->delete();
            $current->clear();
            ActsInSchool::purgeAudit($school);
            ActsInSchool::purgeRoles($school);
            $school->delete();
        }
        DB::setDefaultConnection($original);
        Transactions::useTestBaseline(DB::transactionLevel());
        DB::purge('race_a');
        DB::purge('race_b');
    }
})->with(['demote then demote' => ['demote'], 'archive then demote' => ['archive']]);

/*
 * The lock must be granted before the count's snapshot is taken. Here another process archives admin one and
 * commits while this connection's demotion of admin two is already waiting inside the lock statement, so a
 * check that counted in the same (old-snapshot) statement as it locked would still see admin one as active.
 */
it('counts an admin archived by the transaction it waited for', function (): void {
    $original = DB::getDefaultConnection();
    $config = config("database.connections.{$original}");
    config(['database.connections.race_a' => $config]);
    $current = app(CurrentSchool::class);
    $school = null;
    $holder = null;

    try {
        DB::setDefaultConnection('race_a');
        // race_a has no wrapping transaction, so its baseline is 0.
        Transactions::useTestBaseline(0);
        $school = School::factory()->create();
        $current->set($school);
        $first = app(SaveStaff::class)->handle(['name' => 'Admin One', 'email' => Str::lower((string) Str::ulid()).'@example.com', 'roles' => ['school_admin']]);
        $second = app(SaveStaff::class)->handle(['name' => 'Admin Two', 'email' => Str::lower((string) Str::ulid()).'@example.com', 'roles' => ['school_admin']]);

        // The other process: lock the admin rows as LastSchoolAdmin does, archive admin one, hold for a second, commit.
        $script = <<<'PHP'
            $c = json_decode((string) getenv('RACE'), true);
            $pdo = new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$c['database']}", $c['username'], $c['password'] ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->prepare("select set_config('app.school_id', ?, false)")->execute([$c['school']]);
            $pdo->beginTransaction();
            $pdo->query("select id from staff_roles where role = 'school_admin' order by id for update")->fetchAll();
            $pdo->prepare('update staff set archived_at = now() where id = ?')->execute([$c['staff']]);
            $pdo->query("set application_name = 'staff_race_holder'");
            $pdo->query('select pg_sleep(1)');
            $pdo->commit();
            PHP;
        $db = is_array($config) ? $config : [];
        $env = ['RACE' => (string) json_encode([
            'host' => $db['host'] ?? '127.0.0.1', 'port' => $db['port'] ?? 5432, 'database' => $db['database'] ?? '',
            'username' => $db['username'] ?? '', 'password' => $db['password'] ?? '',
            'school' => $school->id, 'staff' => $first->id,
        ])] + getenv();
        $holder = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        expect($holder)->not->toBeFalse();

        // Its pipes are only flushed at exit, so watch the database instead: once it is in the sleep, it holds
        // the lock and the uncommitted archive.
        $holding = false;
        for ($i = 0; $i < 250 && ! $holding; $i++) {
            usleep(20000);
            $holding = DB::scalar("select count(*) from pg_stat_activity where application_name = 'staff_race_holder' and state = 'active' and query like '%pg_sleep%'") === 1;
        }
        expect($holding)->toBeTrue('the holder process never took the lock');
        expect(Staff::query()->find($first->id)?->archived_at)->toBeNull(); // not committed yet
        $started = microtime(true);

        // Waits for the other process inside the lock statement, then must count with what it committed.
        $error = fieldErrorOf(fn () => app(SaveStaff::class)->handle(['name' => 'Admin Two', 'roles' => ['facilitator']], $second));

        expect(microtime(true) - $started)->toBeGreaterThan(0.3) // it waited for the holder's commit
            ->and($error?->messageKey)->toBe('people.staff.last_admin')
            ->and(Staff::query()->find($first->id)?->archived_at)->not->toBeNull()
            ->and(StaffRole::query()->where('staff_id', $second->id)->pluck('role')->all())->toBe([Role::SchoolAdmin]);
    } finally {
        if (is_resource($holder)) {
            proc_close($holder); // waits for it to finish
        }
        if ($school instanceof School) {
            DB::setDefaultConnection('race_a');
            $current->set($school);
            StaffRole::query()->delete();
            ActsInSchool::purgeBreakSwitches($school);
            Staff::query()->delete();
            $current->clear();
            ActsInSchool::purgeAudit($school);
            ActsInSchool::purgeRoles($school);
            $school->delete();
        }
        DB::setDefaultConnection($original);
        Transactions::useTestBaseline(DB::transactionLevel());
        DB::purge('race_a');
    }
});

it('answers a staff number taken by a save that got in first with the field error, not a database error', function (): void {
    [$a] = twoSchools();
    $raced = false;

    // The other request: it inserts the same staff number after this save has checked and before it writes.
    Staff::creating(function (Staff $staff) use (&$raced): void {
        if (! $raced && $staff->name === 'Second') {
            $raced = true;
            Staff::factory()->create(['name' => 'First', 'staff_no' => 'T-009']);
        }
    });

    $error = fieldErrorOf(fn () => saveStaff($a, ['name' => 'Second', 'staff_no' => 'T-009', 'roles' => []]));

    expect($raced)->toBeTrue()
        ->and($error?->field)->toBe('staff_no')
        ->and($error?->messageKey)->toBe('people.staff.staff_no_taken');
    // (The stand-in for the other request ran inside this save's transaction, so its row went with the rollback.)
    expect(inSchool($a, fn (): bool => Staff::query()->where('name', 'Second')->exists()))->toBeFalse();
});

it('can give every role but support through school records', function (): void {
    // Task 8 carry: no school record, and so no staff role edit, gives Support.
    $expected = [];
    foreach (Role::cases() as $role) {
        if ($role->value !== 'support') {
            $expected[] = $role;
        }
    }

    expect(ActsInSchool::grantableRoles())->toBe($expected)->toHaveCount(count(Role::cases()) - 1);
});

it('gives support only through a grant, never through a staff record', function (): void {
    // Every role is testable (ActsInSchool gives Support through a real grant), but no staff role edit can give it.
    expect(ActsInSchool::testableRoles())->toEqualCanonicalizing(Role::cases())
        ->and(Role::staff())->not->toContain(Role::Support)
        ->and(Role::staff())->toHaveCount(count(Role::cases()) - 3);

    [$a] = twoSchools();
    expect(refusedWith(fn () => inSchool($a, fn () => app(SaveStaff::class)->handle(['name' => 'Sneaky', 'roles' => ['support']]))))
        ->toBe('roles|people.staff.role_invalid');
    expect(inSchool($a, fn (): int => Staff::query()->count()))->toBe(0);
});

it('restores an archived staff member: the date is cleared, the login is bound again and it is audited', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::Facilitator, 'restored@example.com');
    ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $staff = ActsInSchool::staffOf($a, 'restored@example.com');

    inSchool($a, fn () => app(ArchiveStaff::class)->handle($staff));
    expect(bindingsIn($a))->not->toContain(['user_id' => $user->id, 'kind' => 'staff', 'subject_id' => $staff->id, 'matched_on' => 'email'])
        ->and(inSchool($a, fn (): bool => app(SchoolAccess::class)->resolve($user, $a)->isStaff()))->toBeFalse();

    $restored = inSchool($a, fn (): Staff => app(RestoreStaff::class)->handle($staff, 'Came back'));

    expect($restored->archived_at)->toBeNull()
        ->and(bindingsIn($a))->toContain(['user_id' => $user->id, 'kind' => 'staff', 'subject_id' => $staff->id, 'matched_on' => 'email'])
        ->and(inSchool($a, fn (): bool => app(SchoolAccess::class)->resolve($user, $a)->has(Role::Facilitator)))->toBeTrue()
        ->and(inSchool($a, fn (): array => dbRows('select action, reason from audit_events where subject_id = ? and action = ?', [$staff->id, 'people.staff.restored'])))
        ->toBe([['action' => 'people.staff.restored', 'reason' => 'Came back']]);

    // Restoring a staff member who is not archived changes nothing and writes no event.
    inSchool($a, fn () => app(RestoreStaff::class)->handle($restored, 'Again'));
    expect(inSchool($a, fn (): array => dbStrings('select action from audit_events where subject_id = ? and action = ?', [$staff->id, 'people.staff.restored'])))->toHaveCount(1);
});

// --- Roles are the school's own (school roles plan, Task 3) ---

/**
 * A custom role of $school holding exactly $keys.
 *
 * @param  list<string>  $keys
 */
function customRole(School $school, array $keys, string $name = 'Custom'): SchoolRole
{
    return inSchool($school, function () use ($keys, $name): SchoolRole {
        $role = SchoolRole::factory()->create(['name' => $name.' '.Str::random(6)]);
        foreach ($keys as $key) {
            SchoolRolePermission::factory()->create(['role_id' => $role->id, 'permission' => $key]);
        }

        return $role;
    });
}

function builtInRole(School $school, Role $role): SchoolRole
{
    return inSchool($school, fn (): SchoolRole => app(SchoolRoles::class)->builtIn($role));
}

/** @return list<array{role_id: string, role: string|null}> the staff member's rows, by role_id */
function staffRoleRows(School $school, Staff $staff): array
{
    return inSchool($school, fn (): array => array_values(StaffRole::query()->where('staff_id', $staff->id)->orderBy('role_id')->get()
        ->map(fn (StaffRole $row): array => ['role_id' => $row->role_id, 'role' => $row->role?->value])->all()));
}

/**
 * Binds, as the staff form's request would, the access of a principal who may also manage staff, and not roles: one
 * built-in role plus people.staff.manage (a custom role cannot be bound before the access reads the school's roles).
 */
function bindStaffManager(?string $userId = null): AccessContext
{
    $grants = ModuleManifest::fromArray([...Fixtures::THINGS_MANIFEST, 'roleGrants' => ['principal' => ['people.staff.manage']]]);

    return bindAccess(new AccessContext($userId ?? signedInActor(), [Role::Principal], null, [], null, new PermissionRegistry(new ModuleList([...ModuleRegistry::all(), $grants]))));
}

function bindAccess(AccessContext $access): AccessContext
{
    app()->instance(AccessContext::class, $access);

    return $access;
}

/** Signs a new user in, as the request's own, and gives their id for the access bound for them. */
function signedInActor(): string
{
    $user = User::factory()->create();
    Auth::guard('web')->setUser($user);

    return $user->id;
}

function unbindAccess(): void
{
    app()->forgetInstance(AccessContext::class);
}

function archiveIn(School $school, Staff $staff): Staff
{
    return inSchool($school, fn (): Staff => app(ArchiveStaff::class)->handle($staff));
}

function restoreIn(School $school, Staff $staff): Staff
{
    return inSchool($school, fn (): Staff => app(RestoreStaff::class)->handle($staff));
}

it('saves roles given as school role ids, built-in roles or built-in keys, all to the same rows', function (): void {
    [$a] = twoSchools();
    $facilitator = builtInRole($a, Role::Facilitator);
    $librarian = builtInRole($a, Role::Librarian);
    $principal = builtInRole($a, Role::Principal);

    $staff = saveStaff($a, ['name' => 'Dorji', 'roles' => [$facilitator->id, Role::Librarian, 'principal', 'facilitator', Role::Facilitator]]);
    $rows = staffRoleRows($a, $staff);
    $ids = inSchool($a, fn (): array => StaffRole::query()->where('staff_id', $staff->id)->orderBy('role_id')->pluck('id')->all());

    expect(array_column($rows, 'role_id'))->toEqualCanonicalizing([$facilitator->id, $librarian->id, $principal->id])
        ->and($rows)->toHaveCount(3);

    // The same three, each named another way: nothing is deleted or added.
    saveStaff($a, ['name' => 'Dorji', 'roles' => [Role::Facilitator, $librarian->id, 'principal']], $staff);
    expect(inSchool($a, fn (): array => StaffRole::query()->where('staff_id', $staff->id)->orderBy('role_id')->pluck('id')->all()))->toBe($ids);
});

it('gives a staff member a custom role of their own school', function (): void {
    [$a] = twoSchools();
    $custom = customRole($a, ['people.student.view'], 'Website editor');

    $staff = saveStaff($a, ['name' => 'Tshering', 'roles' => [$custom->id]]);

    expect(staffRoleRows($a, $staff))->toBe([['role_id' => $custom->id, 'role' => null]]);
});

it('refuses a role id of another school as role_invalid and writes nothing', function (): void {
    [$a, $b] = twoSchools();
    $theirs = [builtInRole($b, Role::SchoolAdmin)->id, customRole($b, ['people.student.view'])->id];

    foreach ($theirs as $id) {
        expect(refusedWith(fn () => saveStaff($a, ['name' => 'Sneaky', 'roles' => [$id]])))->toBe('roles|people.staff.role_invalid');
    }
    // Not a role at all: a stray id, or text that is neither a key nor an id.
    expect(refusedWith(fn () => saveStaff($a, ['name' => 'Sneaky', 'roles' => [(string) Str::uuid7()]])))->toBe('roles|people.staff.role_invalid')
        ->and(refusedWith(fn () => saveStaff($a, ['name' => 'Sneaky', 'roles' => ['not-a-role']])))->toBe('roles|people.staff.role_invalid')
        ->and(refusedWith(fn () => saveStaff($a, ['name' => 'Sneaky', 'roles' => [42]])))->toBe('roles|people.staff.role_invalid');

    expect(inSchool($a, fn (): int => Staff::query()->count()))->toBe(0)
        ->and(inSchool($a, fn (): int => StaffRole::query()->count()))->toBe(0);
});

it('keeps the legacy role column in step: the built-in key for a built-in role, null for a custom one', function (): void {
    [$a] = twoSchools();
    $custom = customRole($a, ['people.student.view']);
    $staff = saveStaff($a, ['name' => 'Kinley', 'roles' => []]);

    // Whatever role a caller writes, the row's role follows its role_id.
    $rows = inSchool($a, fn (): array => [
        StaffRole::factory()->forRole($custom)->create(['staff_id' => $staff->id, 'role' => Role::Accountant])->role,
        StaffRole::factory()->create(['staff_id' => $staff->id, 'role_id' => app(SchoolRoles::class)->builtIn(Role::Librarian)->id, 'role' => Role::SchoolAdmin])->role,
        StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => Role::Accountant])->role,
    ]);

    expect($rows)->toBe([null, Role::Librarian, Role::Accountant])
        ->and(inSchool($a, fn (): array => dbRows('select role from staff_roles where staff_id = ? order by role nulls first', [$staff->id])))
        ->toBe([['role' => null], ['role' => 'accountant'], ['role' => 'librarian']]);
});

it('still refuses removing the school admin role from the last active admin, also when it was renamed', function (): void {
    [$a] = twoSchools();
    $admin = builtInRole($a, Role::SchoolAdmin);
    inSchool($a, fn () => $admin->fill(['name' => 'Head of school'])->save());
    $first = saveStaff($a, ['name' => 'Admin One', 'roles' => [$admin->id]]);

    expect(refusedWith(fn () => saveStaff($a, ['name' => 'Admin One', 'roles' => ['facilitator']], $first)))->toBe('roles|people.staff.last_admin')
        ->and(refusedWith(fn () => archiveIn($a, $first)))->toBe('roles|people.staff.last_admin')
        ->and(staffRoleRows($a, $first))->toBe([['role_id' => $admin->id, 'role' => 'school_admin']]);

    // A second admin, given by key: now the first may go.
    saveStaff($a, ['name' => 'Admin Two', 'roles' => ['school_admin']]);
    saveStaff($a, ['name' => 'Admin One', 'roles' => ['facilitator']], $first);
    expect(staffRoleRows($a, $first)[0]['role'])->toBe('facilitator');
});

it('lets the first admin of a new school hold the built-in school admin role', function (): void {
    $school = School::factory()->create();

    inSchool($school, fn () => app(CreateFirstAdmin::class)->create('First Admin', 'first@example.com', null));

    $staff = inSchool($school, fn (): Staff => Staff::query()->sole());
    expect(staffRoleRows($school, $staff))->toBe([['role_id' => builtInRole($school, Role::SchoolAdmin)->id, 'role' => 'school_admin']]);
});

it('refuses a staff manager without roles.manage giving the school admin role, to themselves or anyone, and writes nothing', function (): void {
    [$a] = twoSchools();
    $me = saveStaff($a, ['name' => 'Me', 'roles' => ['principal']]);
    saveStaff($a, ['name' => 'The Admin', 'roles' => ['school_admin']]);
    $admin = builtInRole($a, Role::SchoolAdmin);
    bindStaffManager();
    $before = inSchool($a, fn (): array => [Staff::query()->count(), StaffRole::query()->count()]);

    expect(refusedWith(fn () => saveStaff($a, ['name' => 'Me', 'roles' => ['principal', 'school_admin']], $me)))->toBe('roles|people.staff.role_beyond_own')
        ->and(refusedWith(fn () => saveStaff($a, ['name' => 'Me', 'roles' => [$admin->id]], $me)))->toBe('roles|people.staff.role_beyond_own')
        ->and(refusedWith(fn () => saveStaff($a, ['name' => 'Friend', 'roles' => [Role::SchoolAdmin]])))->toBe('roles|people.staff.role_beyond_own')
        ->and(inSchool($a, fn (): array => [Staff::query()->count(), StaffRole::query()->count()]))->toBe($before)
        ->and(staffRoleRows($a, $me)[0]['role'])->toBe('principal');
});

it('refuses giving a role that grants a permission the acting person lacks; allows one within their own permissions', function (): void {
    [$a] = twoSchools();
    $within = customRole($a, ['people.student.view', 'people.staff.manage']);  // the principal holds both, here
    $beyond = customRole($a, ['people.student.view', 'ledger.journal.post']);  // the principal may not post journals
    $holder = saveStaff($a, ['name' => 'Holder', 'roles' => [$beyond->id]]);    // no access bound: given freely
    bindStaffManager();

    // Giving the stronger role is refused; so is taking it away from someone who holds it.
    expect(refusedWith(fn () => saveStaff($a, ['name' => 'New', 'roles' => [$beyond->id]])))->toBe('roles|people.staff.role_beyond_own')
        ->and(refusedWith(fn () => saveStaff($a, ['name' => 'Holder', 'roles' => [$within->id]], $holder)))->toBe('roles|people.staff.role_beyond_own')
        // A built-in role beyond theirs too (the accountant may post journals).
        ->and(refusedWith(fn () => saveStaff($a, ['name' => 'New', 'roles' => ['accountant']])))->toBe('roles|people.staff.role_beyond_own')
        ->and(staffRoleRows($a, $holder))->toBe([['role_id' => $beyond->id, 'role' => null]]);

    // The role within theirs is given; the stronger one the holder keeps may be sent back unchanged with it.
    $new = saveStaff($a, ['name' => 'New', 'roles' => [$within->id, 'librarian']]);
    saveStaff($a, ['name' => 'Holder renamed', 'roles' => [$beyond->id, $within->id]], $holder);

    expect(array_column(staffRoleRows($a, $new), 'role_id'))->toEqualCanonicalizing([$within->id, builtInRole($a, Role::Librarian)->id])
        ->and(array_column(staffRoleRows($a, $holder), 'role_id'))->toEqualCanonicalizing([$beyond->id, $within->id]);
});

it('refuses a staff manager without roles.manage changing the email or phone of a school admin, and binds nobody', function (): void {
    [$a] = twoSchools();
    $admin = saveStaff($a, ['name' => 'The Admin', 'email' => 'admin@example.com', 'phone' => '17000001', 'roles' => ['school_admin']]);
    // The staff manager has proved their own email and phone.
    $mine = app(IdentityBinder::class)->onVerified(identifierOf('mine@example.com'));
    app(IdentityBinder::class)->onVerified(identifierOf('17999999'));
    bindStaffManager();

    $asked = ['name' => 'The Admin', 'roles' => ['school_admin']];
    expect(refusedWith(fn () => saveStaff($a, [...$asked, 'email' => 'mine@example.com'], $admin)))->toBe('roles|people.staff.role_beyond_own')
        ->and(refusedWith(fn () => saveStaff($a, [...$asked, 'phone' => '17999999'], $admin)))->toBe('roles|people.staff.role_beyond_own')
        // Also while asking to drop the admin role in the same save.
        ->and(refusedWith(fn () => saveStaff($a, ['name' => 'The Admin', 'email' => 'mine@example.com', 'roles' => []], $admin)))->toBe('roles|people.staff.role_beyond_own');

    $stored = inSchool($a, fn (): ?Staff => Staff::query()->find($admin->id));
    expect([$stored?->email, $stored?->phone])->toBe(['admin@example.com', '+97517000001'])
        ->and(collect(bindingsIn($a))->where('user_id', $mine->id)->all())->toBe([]);

    // The form re-sends the contact unchanged: that is no change, and the name may still be edited.
    saveStaff($a, [...$asked, 'name' => 'The Admin Renamed', 'email' => ' Admin@example.com', 'phone' => '17 00 00 01'], $admin);
    expect(inSchool($a, fn (): ?string => Staff::query()->find($admin->id)?->name))->toBe('The Admin Renamed');
});

it('allows the same change on a staff member whose roles are within the actor\'s own', function (): void {
    [$a] = twoSchools();
    $librarian = saveStaff($a, ['name' => 'Librarian', 'email' => 'lib@example.com', 'roles' => ['librarian']]);
    $user = app(IdentityBinder::class)->onVerified(identifierOf('lib.new@example.com'));
    bindStaffManager();

    saveStaff($a, ['name' => 'Librarian', 'email' => 'lib.new@example.com', 'phone' => '17123123', 'roles' => ['librarian']], $librarian);

    expect(inSchool($a, fn (): ?string => Staff::query()->find($librarian->id)?->email))->toBe('lib.new@example.com')
        ->and(bindingsIn($a))->toBe([['user_id' => $user->id, 'kind' => 'staff', 'subject_id' => $librarian->id, 'matched_on' => 'email']]);
});

it('refuses the same person archiving or restoring a school admin', function (): void {
    [$a] = twoSchools();
    $first = saveStaff($a, ['name' => 'Admin One', 'roles' => ['school_admin']]);
    $second = saveStaff($a, ['name' => 'Admin Two', 'roles' => ['school_admin']]);
    $librarian = saveStaff($a, ['name' => 'Librarian', 'roles' => ['librarian']]);
    archiveIn($a, $second); // by the school admin's own hand (no access bound here)
    bindStaffManager();

    expect(refusedWith(fn () => archiveIn($a, $first)))->toBe('roles|people.staff.beyond_own')
        ->and(refusedWith(fn () => restoreIn($a, $second)))->toBe('roles|people.staff.beyond_own')
        ->and(inSchool($a, fn (): array => [Staff::query()->find($first->id)?->archived_at, Staff::query()->find($second->id)?->archived_at !== null]))
        ->toBe([null, true]);

    // Someone within their own: both work.
    expect(archiveIn($a, $librarian)->archived_at)->not->toBeNull()
        ->and(restoreIn($a, $librarian)->archived_at)->toBeNull();
});

it('lets a roles manager give any role, change any contact and archive or restore anyone', function (): void {
    [$a] = twoSchools();
    $first = saveStaff($a, ['name' => 'Admin One', 'email' => 'one@example.com', 'roles' => ['school_admin']]);
    $beyond = customRole($a, ['ledger.journal.post', 'settings.modules.manage']);
    bindAccess(new AccessContext(signedInActor(), [Role::SchoolAdmin], null, [], null, app(PermissionRegistry::class)));

    $second = saveStaff($a, ['name' => 'Admin Two', 'roles' => ['school_admin', $beyond->id]]);
    saveStaff($a, ['name' => 'Admin One', 'email' => 'one.new@example.com', 'roles' => ['school_admin']], $first);
    archiveIn($a, $second);
    restoreIn($a, $second);

    expect(inSchool($a, fn (): ?string => Staff::query()->find($first->id)?->email))->toBe('one.new@example.com')
        ->and(inSchool($a, fn (): mixed => Staff::query()->find($second->id)?->archived_at))->toBeNull()
        ->and(staffRoleRows($a, $second))->toHaveCount(2);
});

it('lets support still give the school admin role', function (): void {
    [$a] = twoSchools();
    $admin = saveStaff($a, ['name' => 'The Admin', 'email' => 'admin@example.com', 'roles' => ['school_admin']]);
    bindAccess(AccessContext::support(signedInActor(), app(PermissionRegistry::class)));

    $staff = saveStaff($a, ['name' => 'New Admin', 'roles' => ['school_admin']]);
    saveStaff($a, ['name' => 'The Admin', 'email' => 'admin.new@example.com', 'roles' => ['school_admin']], $admin);

    expect(staffRoleRows($a, $staff)[0]['role'])->toBe('school_admin')
        ->and(inSchool($a, fn (): ?string => Staff::query()->find($admin->id)?->email))->toBe('admin.new@example.com');
});

it('refuses a staff change made under an access bound for someone other than the signed-in user', function (): void {
    [$a] = twoSchools();
    $librarian = saveStaff($a, ['name' => 'Librarian', 'email' => 'lib@example.com', 'roles' => ['librarian']]);
    $before = inSchool($a, fn (): array => [Staff::query()->count(), StaffRole::query()->count()]);

    // Bound for one person while another, or nobody, is signed in: refused, never skipped as if unbound (R13).
    foreach ([fn () => bindStaffManager((string) Str::uuid7()), fn () => bindAccess(new AccessContext((string) Str::uuid7(), [Role::SchoolAdmin], null, [], null, app(PermissionRegistry::class)))] as $bind) {
        signedInActor();
        $bind();
        expect(fn () => saveStaff($a, ['name' => 'Friend', 'roles' => ['librarian']]))->toThrow(AuthorizationException::class)
            ->and(fn () => saveStaff($a, ['name' => 'Librarian', 'email' => 'lib.new@example.com', 'roles' => ['librarian']], $librarian))->toThrow(AuthorizationException::class)
            ->and(fn () => archiveIn($a, $librarian))->toThrow(AuthorizationException::class);
        Auth::guard('web')->logout();
        expect(fn () => saveStaff($a, ['name' => 'Friend', 'roles' => ['librarian']]))->toThrow(AuthorizationException::class);
    }

    expect(inSchool($a, fn (): array => [Staff::query()->count(), StaffRole::query()->count()]))->toBe($before)
        ->and(inSchool($a, fn (): ?string => Staff::query()->find($librarian->id)?->email))->toBe('lib@example.com');
});

it('lets support, signed in the real way, give the school admin role (R12 with the signed-in check)', function (): void {
    [$a] = twoSchools();
    ActsInSchool::asSupport($a);

    $staff = saveStaff($a, ['name' => 'New Admin', 'roles' => ['school_admin']]);

    expect(staffRoleRows($a, $staff)[0]['role'])->toBe('school_admin');
});

it('with no access bound, any role may be given (first admin, seeders)', function (): void {
    [$a] = twoSchools();
    unbindAccess();
    $beyond = customRole($a, ['ledger.journal.post', 'settings.modules.manage']);

    $staff = saveStaff($a, ['name' => 'Seeded', 'email' => 'seeded@example.com', 'roles' => ['school_admin', 'accountant', $beyond->id]]);
    saveStaff($a, ['name' => 'Seeded', 'email' => 'seeded.new@example.com', 'roles' => ['school_admin']], $staff);

    expect(staffRoleRows($a, $staff))->toBe([['role_id' => builtInRole($a, Role::SchoolAdmin)->id, 'role' => 'school_admin']])
        ->and(inSchool($a, fn (): ?string => Staff::query()->find($staff->id)?->email))->toBe('seeded.new@example.com');
});

/**
 * Every statement $callback runs, in order.
 *
 * @return list<string>
 */
function statementsOf(Closure $callback): array
{
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    $callback();

    return $sql;
}

it('locks the staff row first in a save, an archive and a restore, so the role check and the write see one state', function (string $action): void {
    [$a] = twoSchools();
    saveStaff($a, ['name' => 'Admin One', 'roles' => ['school_admin']]);
    $admin = saveStaff($a, ['name' => 'Admin Two', 'email' => 'two@example.com', 'roles' => ['school_admin']]);
    $librarian = saveStaff($a, ['name' => 'Librarian', 'email' => 'lib@example.com', 'roles' => ['librarian']]);
    if ($action === 'restore') {
        archiveIn($a, $librarian);
    }
    bindStaffManager();

    $sql = statementsOf(fn () => match ($action) {
        'save' => saveStaff($a, ['name' => 'Librarian', 'email' => 'lib.new@example.com', 'roles' => ['librarian']], $librarian),
        'archive' => archiveIn($a, $librarian),
        'restore' => restoreIn($a, $librarian),
        // By the school admin's own hand: the staff row is locked before LastSchoolAdmin locks the admin rows.
        'admin' => (function () use ($a, $admin): Staff {
            unbindAccess();

            return saveStaff($a, ['name' => 'Admin Two', 'roles' => []], $admin);
        })(),
        default => throw new LogicException("No case [{$action}]."),
    });

    $staffLock = array_find_key($sql, fn (string $q): bool => str_contains($q, 'from "staff" where') && str_contains($q, 'for update'));
    $firstRoleRead = array_find_key($sql, fn (string $q): bool => str_contains($q, '"staff_roles"'));

    expect($staffLock)->not->toBeNull('the staff row is not locked')
        ->and($firstRoleRead)->not->toBeNull('no staff role was read')
        ->and($staffLock !== null && $firstRoleRead !== null && $staffLock < $firstRoleRead)->toBeTrue('the staff row is locked after a staff role read');
})->with(['save', 'archive', 'restore', 'admin']);
