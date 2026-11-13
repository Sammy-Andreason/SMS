<?php

declare(strict_types=1);

use App\Modules\People\Actions\ArchiveStaff;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\DB;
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
    inSchool($a, fn () => Guardian::factory()->create(['email' => 'pema@example.com']));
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
    inSchool($a, fn () => Guardian::factory()->create(['email' => 'pema@example.com']));
    $token = apiSignIn('pema@example.com', (string) Str::uuid());
    probe($token, $a->id)->assertOk();

    $a->forceFill(['is_active' => false])->save();

    assertForbidden(probe($token, $a->id));
});

it('returns 403 with a still-valid token after the school changes the guardian\'s phone', function (): void {
    [$a] = twoSchools();
    $guardian = inSchool($a, fn () => Guardian::factory()->create(['phone' => '+97517300001']));
    $token = apiSignIn('17300001', (string) Str::uuid());
    probe($token, $a->id)->assertOk()->assertJsonPath('roles', ['parent']);

    // What SaveGuardian (Task 11) does: save the new contact and reconcile the bindings in one transaction.
    inSchool($a, fn () => DB::transaction(function () use ($guardian): void {
        $guardian->update(['phone' => '+97517300002']);
        app(IdentityBinder::class)->contactChanged(SubjectKind::Guardian, $guardian->id, null, '+97517300001', null, '+97517300002');
    }));

    assertForbidden(probe($token, $a->id));
});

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
