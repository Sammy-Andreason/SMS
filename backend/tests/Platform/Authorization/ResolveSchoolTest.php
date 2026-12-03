<?php

declare(strict_types=1);

use App\Modules\People\Actions\ArchiveStaff;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Models\UserIdentifier;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ActsInSchool;

beforeEach(function (): void {
    Mail::fake();
    fakeSmsInstall();
    app(LoginCodeService::class)->generateCodeUsing(fn (): string => '123456');

    // A probe on the real school stack. No `can:` on purpose: this suite tests the middleware itself.
    Route::middleware(['api', 'auth:sanctum', 'school'])->get('api/v1/schools/{school}/probe', fn (): array => [
        'current_school' => app(CurrentSchool::class)->id(),
        'db_setting' => dbSchoolSetting(),
        'roles' => array_map(fn (Role $role): string => $role->value, app(AccessContext::class)->roles),
    ]);
});

/** @return TestResponse<Response> */
function probe(string $token, string $school): TestResponse
{
    return http()->withToken($token)->getJson("/api/v1/schools/{$school}/probe");
}

/** @param  TestResponse<Response>  $response */
function assertForbidden(TestResponse $response): void
{
    $response->assertStatus(403)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'school.forbidden');
}

it('returns 403 school.forbidden for a school the user has no binding in', function (): void {
    [$a, $b] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->withChild()->create(['email' => 'pema@example.com']));
    $token = apiSignIn('pema@example.com', (string) Str::uuid());

    probe($token, $a->id)->assertOk()->assertJsonPath('roles', ['parent']);

    $other = probe($token, $b->id);
    assertForbidden($other);

    // An unknown uuid, a malformed id and a slug answer exactly as a real school without access does, so the
    // response never tells whether a school exists.
    foreach ([(string) Str::uuid7(), 'not-a-uuid', $b->slug] as $param) {
        $response = probe($token, $param);
        assertForbidden($response);
        expect($response->getContent())->toBe($other->getContent());
    }
});

it('returns 403 with a still-valid token after the staff member is archived', function (): void {
    [$a] = twoSchools();
    $staff = inSchool($a, function (): Staff {
        $staff = Staff::factory()->create(['email' => 'tashi@example.com']);
        StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => Role::Facilitator]);

        return $staff;
    });
    $token = apiSignIn('tashi@example.com', (string) Str::uuid());
    probe($token, $a->id)->assertOk()->assertJsonPath('roles', ['facilitator']);

    inSchool($a, fn () => app(ArchiveStaff::class)->handle($staff));

    assertForbidden(probe($token, $a->id));
});

it('returns 403 with a still-valid token after the school is deactivated', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->withChild()->create(['email' => 'pema@example.com']));
    $token = apiSignIn('pema@example.com', (string) Str::uuid());
    probe($token, $a->id)->assertOk();

    $a->forceFill(['is_active' => false])->save();

    assertForbidden(probe($token, $a->id));
});

/**
 * A signed-in user bound to one record of each kind's school, with the record and the token.
 *
 * @return array{0: School, 1: Model, 2: string}
 */
function boundRecord(string $kind): array
{
    [$a] = twoSchools();
    $record = inSchool($a, function () use ($kind): Model {
        if ($kind === 'staff') {
            $staff = Staff::factory()->create(['email' => 'first@example.com']);
            StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => Role::SchoolAdmin]);

            return $staff;
        }

        return $kind === 'guardian'
            ? Guardian::factory()->withChild()->create(['email' => 'first@example.com'])
            : Student::factory()->create(['email' => 'first@example.com', 'login_enabled' => true]);
    });
    $token = apiSignIn('first@example.com', (string) Str::uuid());
    probe($token, $a->id)->assertOk();

    return [$a, $record, $token];
}

// The security core (ARCHITECTURE 3.12): no Action and no IdentityBinder call here. The model's own saved hook
// reconciles the bindings, whoever writes the record.
it('returns 403 on the next request after a contact is changed through the bare model', function (string $kind): void {
    [$a, $record, $token] = boundRecord($kind);

    inSchool($a, fn () => $record->update(['email' => 'second@example.com']));

    assertForbidden(probe($token, $a->id));
    expect(bindingsIn($a))->toBe([]);
})->with(['staff', 'guardian', 'student']);

// A write that fires no model events leaves the school_logins row behind. Access is worked out from live
// bindings only, so the stale row grants nothing.
it('returns 403 after a contact is changed by a write that fires no model events', function (string $kind): void {
    [$a, $record, $token] = boundRecord($kind);

    inSchool($a, fn () => $record->newQuery()->whereKey($record->getKey())->update(['email' => 'second@example.com']));

    expect(bindingsIn($a))->toHaveCount(1);
    assertForbidden(probe($token, $a->id));

    // Putting the proved contact back restores access: the binding was never the authority, the record is.
    inSchool($a, fn () => $record->newQuery()->whereKey($record->getKey())->update(['email' => 'first@example.com']));
    probe($token, $a->id)->assertOk();
})->with(['staff', 'guardian', 'student']);

it('returns 403 once the user no longer holds the identifier the binding was matched on', function (): void {
    [$a, , $token] = boundRecord('guardian');

    UserIdentifier::query()->where('value', 'first@example.com')->update(['verified_at' => null]);

    assertForbidden(probe($token, $a->id));
});

it('returns 403 after a student leaves or a staff member is archived through the bare model', function (string $kind, string $column, mixed $value): void {
    [$a, $record, $token] = boundRecord($kind);

    inSchool($a, fn () => $record->update([$column => $value]));

    assertForbidden(probe($token, $a->id));
    expect(bindingsIn($a))->toBe([]);
})->with([
    'student left' => ['student', 'status', StudentStatus::Left],
    'student login switched off' => ['student', 'login_enabled', false],
    'staff archived' => ['staff', 'archived_at', '2026-11-13 00:00:00+00'],
]);

it('sets CurrentSchool and clears it on 403', function (): void {
    [$a, $b] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::Principal);
    $token = $user->createToken((string) Str::uuid())->plainTextToken;

    probe($token, $a->id)->assertOk()->assertExactJson([
        'current_school' => $a->id,
        'db_setting' => $a->id,
        'roles' => ['principal'],
    ]);
    // Nothing outlives the request: no school, no RLS setting, no access context.
    expect(app(CurrentSchool::class)->get())->toBeNull()
        ->and(dbSchoolSetting())->toBe('')
        ->and(app()->bound(AccessContext::class))->toBeFalse();

    assertForbidden(probe($token, $b->id));
    expect(app(CurrentSchool::class)->get())->toBeNull()
        ->and(dbSchoolSetting())->toBe('')
        ->and(app()->bound(AccessContext::class))->toBeFalse();
});

it('re-reads roles on every request', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::Librarian);
    $token = $user->createToken((string) Str::uuid())->plainTextToken;
    probe($token, $a->id)->assertJsonPath('roles', ['librarian']);

    inSchool($a, fn () => StaffRole::factory()->create(['staff_id' => Staff::query()->sole()->id, 'role' => Role::Principal]));

    probe($token, $a->id)->assertJsonPath('roles', ['principal', 'librarian']);
});

it('answers 401, not 403, without a token', function (): void {
    [$a] = twoSchools();

    http()->getJson("/api/v1/schools/{$a->id}/probe")->assertStatus(401)->assertJsonPath('code', 'auth.unauthenticated');
});

it('hands a controller the resolved School when it type-hints one', function (): void {
    // The route key of School is its slug (web routes); the API parameter is the uuid. Without the middleware
    // putting the model on the route, implicit binding would look the uuid up as a slug and answer 404.
    Route::middleware(['api', 'auth:sanctum', 'school'])
        ->get('api/v1/schools/{school}/typed', fn (School $school): array => ['id' => $school->id, 'slug' => $school->slug]);
    [$a] = twoSchools();
    $token = ActsInSchool::userWithRole($a, Role::Principal)->createToken((string) Str::uuid())->plainTextToken;

    http()->withToken($token)->getJson("/api/v1/schools/{$a->id}/typed")->assertOk()->assertExactJson(['id' => $a->id, 'slug' => $a->slug]);
});

it('puts the user into the log context for the request, and takes it out afterwards', function (): void {
    Route::middleware(['api', 'auth:sanctum', 'school'])
        ->get('api/v1/schools/{school}/context', fn (): array => ['user_id' => Context::get('user_id'), 'school_id' => Context::get('school_id')]);
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::Principal);
    $token = $user->createToken((string) Str::uuid())->plainTextToken;

    http()->withToken($token)->getJson("/api/v1/schools/{$a->id}/context")->assertOk()->assertExactJson(['user_id' => $user->id, 'school_id' => $a->id]);

    expect(Context::has('user_id'))->toBeFalse()->and(Context::has('school_id'))->toBeFalse();
});
