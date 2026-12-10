<?php

declare(strict_types=1);

use App\Modules\People\Actions\ArchiveStaff;
use App\Modules\People\Actions\RestoreStaff;
use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;

/**
 * @param  array<string, mixed>  $data
 */
function saveStaff(School $school, array $data, ?Staff $staff = null): Staff
{
    return inSchool($school, fn (): Staff => app(SaveStaff::class)->handle($data, $staff));
}

/** @return list<string> */
function staffRoles(School $school, Staff $staff): array
{
    return inSchool($school, fn (): array => array_values(StaffRole::query()->where('staff_id', $staff->id)->orderBy('role')->get()
        ->map(fn (StaffRole $row): string => $row->role->value)->all()));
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
        $first = app(SaveStaff::class)->handle(['name' => 'Admin One', 'roles' => ['school_admin']]);
        $second = app(SaveStaff::class)->handle(['name' => 'Admin Two', 'roles' => ['school_admin']]);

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
        $first = app(SaveStaff::class)->handle(['name' => 'Admin One', 'roles' => ['school_admin']]);
        $second = app(SaveStaff::class)->handle(['name' => 'Admin Two', 'roles' => ['school_admin']]);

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
