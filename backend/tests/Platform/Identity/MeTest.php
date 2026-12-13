<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Role;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Mail::fake();
    fakeSmsInstall();
    app(LoginCodeService::class)->generateCodeUsing(fn (): string => '123456');
});

/**
 * GET /api/v1/me with $token, as JSON.
 *
 * @return array<mixed>
 */
function me(string $token): array
{
    $json = http()->withToken($token)->getJson('/api/v1/me')->assertOk()->json();

    return is_array($json) ? $json : [];
}

/**
 * The schools of /me, keyed by school id.
 *
 * @return array<string, array<string, mixed>>
 */
function meSchools(string $token): array
{
    return apiRowsBy(me($token)['schools'] ?? []);
}

it('lists a parent\'s schools with roles across two schools', function (): void {
    [$a, $b] = twoSchools();
    $a->forceFill(['name' => 'Hillview School'])->save();
    $b->forceFill(['name' => 'Riverside School'])->save();
    inSchool($a, fn () => Guardian::factory()->withChild()->create(['email' => 'pema@example.com', 'name' => 'Pema Dema']));
    inSchool($b, fn () => Guardian::factory()->withChild()->create(['email' => 'pema@example.com', 'name' => 'Pema Dema']));
    $token = apiSignIn('pema@example.com', (string) Str::uuid());

    $body = me($token);
    expect($body['user'])->toHaveKeys(['id', 'display_name']);

    $schools = meSchools($token);
    expect(array_keys($schools))->toEqualCanonicalizing([$a->id, $b->id])
        ->and($schools[$a->id])->toBe([
            'id' => $a->id, 'name' => 'Hillview School', 'slug' => $a->slug, 'logo_url' => null,
            'roles' => ['parent'], 'role_names' => ['Parent'], 'unread_count' => 0,
        ])
        ->and($schools[$b->id]['name'])->toBe('Riverside School')
        ->and($schools[$b->id]['roles'])->toBe(['parent']);
});

it('lists a facilitator who is also a parent with both roles in one school', function (): void {
    [$a] = twoSchools();
    inSchool($a, function (): void {
        $staff = Staff::factory()->create(['email' => 'tashi@example.com']);
        StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => Role::Facilitator]);
        Guardian::factory()->withChild()->create(['email' => 'tashi@example.com']);
    });
    $token = apiSignIn('tashi@example.com', (string) Str::uuid());

    expect(meSchools($token)[$a->id])->toMatchArray([
        'roles' => ['facilitator', 'parent', 'staff'],
        'role_names' => ['Facilitator', 'Parent'],
    ]);
});

it('lists staff for a person whose only role is a custom one, with its name in role_names', function (): void {
    [$a] = twoSchools();
    inSchool($a, function (): void {
        $role = SchoolRole::factory()->create(['name' => 'Website editor']);
        $staff = Staff::factory()->create(['email' => 'karma@example.com']);
        StaffRole::factory()->forRole($role)->create(['staff_id' => $staff->id]);
    });
    $token = apiSignIn('karma@example.com', (string) Str::uuid());

    expect(meSchools($token)[$a->id])->toMatchArray([
        'roles' => ['staff'],
        'role_names' => ['Website editor'],
    ]);
});

it('leaves out a school where every link of the guardian has ended', function (): void {
    [$a, $b] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->withChild()->create(['email' => 'pema@example.com']));
    $ended = inSchool($b, fn () => Guardian::factory()->withChild()->create(['email' => 'pema@example.com']));
    $token = apiSignIn('pema@example.com', (string) Str::uuid());
    expect(array_keys(meSchools($token)))->toEqualCanonicalizing([$a->id, $b->id]);

    inSchool($b, fn () => GuardianStudent::query()->where('guardian_id', $ended->id)->update(['ended_at' => now(), 'ended_by_user_id' => User::factory()->create()->id, 'end_reason' => 'Moved away']));

    expect(array_keys(meSchools($token)))->toBe([$a->id]);
});

it('leaves out a school where the guardian\'s only child has left', function (): void {
    [$a, $b] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->withChild()->create(['email' => 'pema@example.com']));
    $inB = inSchool($b, fn () => Guardian::factory()->withChild()->create(['email' => 'pema@example.com']));
    $token = apiSignIn('pema@example.com', (string) Str::uuid());
    expect(array_keys(meSchools($token)))->toEqualCanonicalizing([$a->id, $b->id]);

    inSchool($b, fn () => Student::query()->whereIn('id', GuardianStudent::query()->where('guardian_id', $inB->id)->select('student_id'))->sole()->forceFill(['status' => StudentStatus::Left])->save());

    expect(array_keys(meSchools($token)))->toBe([$a->id]);
});

it('never lists support access', function (): void {
    [$a, $b] = twoSchools();
    $owner = platformOwner('owner@example.com');
    inSchool($a, fn () => Guardian::factory()->withChild()->create(['email' => 'owner@example.com']));
    grantSupport($a);
    grantSupport($b);
    $token = $owner->createToken((string) Str::uuid(), [])->plainTextToken;

    expect(me($token)['schools'])->toBe([]);
});

it('lists a student with the student role', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Student::factory()->create(['email' => 'sonam@example.com', 'login_enabled' => true]));
    $token = apiSignIn('sonam@example.com', (string) Str::uuid());

    expect(meSchools($token)[$a->id])->toMatchArray(['roles' => ['student'], 'role_names' => ['Student']]);
});

it('answers 401 problem+json without a token', function (): void {
    http()->getJson('/api/v1/me')
        ->assertStatus(401)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'auth.unauthenticated');
});
