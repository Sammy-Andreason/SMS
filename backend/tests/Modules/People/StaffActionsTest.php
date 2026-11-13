<?php

declare(strict_types=1);

use App\Modules\People\Actions\ArchiveStaff;
use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Role;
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
it('lets only one of two concurrent demotions of two admins succeed', function (): void {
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
        $school = School::factory()->create();
        $current->set($school);
        $first = app(SaveStaff::class)->handle(['name' => 'Admin One', 'roles' => ['school_admin']]);
        $second = app(SaveStaff::class)->handle(['name' => 'Admin Two', 'roles' => ['school_admin']]);

        // Connection A demotes the first admin and keeps its transaction open.
        DB::connection('race_a')->beginTransaction();
        app(SaveStaff::class)->handle(['name' => 'Admin One', 'roles' => ['facilitator']], $first);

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
            ->and(StaffRole::query()->where('role', Role::SchoolAdmin)->pluck('staff_id')->all())->toBe([$second->id]);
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
            $school->delete();
        }
        DB::setDefaultConnection($original);
        DB::purge('race_a');
        DB::purge('race_b');
    }
});
