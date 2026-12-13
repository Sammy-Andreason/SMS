<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActsInSchool;

function accessIn(School $school, User $user): AccessContext
{
    return inSchool($school, fn (): AccessContext => app(SchoolAccess::class)->resolve($user, $school->fresh() ?? $school));
}

/** @return list<string> */
function roleValues(AccessContext $access): array
{
    return array_map(fn (Role $role): string => $role->value, $access->roles);
}

it('gives staff roles in the bound school only', function (): void {
    [$a, $b] = twoSchools();
    $staff = inSchool($a, function (): Staff {
        $staff = Staff::factory()->create(['email' => 'dorji@example.com']);
        StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => Role::Librarian]);
        StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => Role::Facilitator]);

        return $staff;
    });
    // B has a staff record with the same name but another contact: no binding, so no roles there.
    inSchool($b, fn () => StaffRole::factory()->create(['staff_id' => Staff::factory()->create(['email' => 'other@example.com'])->id, 'role' => Role::SchoolAdmin]));

    $user = app(IdentityBinder::class)->onVerified(identifierOf('dorji@example.com'));

    $inA = accessIn($a, $user);
    expect(roleValues($inA))->toBe(['facilitator', 'librarian'])
        ->and($inA->staffId)->toBe($staff->id)
        ->and($inA->guardianIds)->toBe([])
        ->and($inA->studentId)->toBeNull()
        ->and($inA->can('app.sections.view'))->toBeTrue()
        ->and($inA->can('people.staff.manage'))->toBeFalse();

    $inB = accessIn($b, $user);
    expect($inB->roles)->toBe([])->and($inB->staffId)->toBeNull()->and($inB->can('school.structure.view'))->toBeFalse();
});

it('takes the first live student binding as the student, when one login reaches two student records', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn (): array => [
        Student::factory()->create(['phone' => '+97517100002', 'login_enabled' => true]),
        Student::factory()->create(['phone' => '+97517100002', 'login_enabled' => true]),
    ]);

    $user = app(IdentityBinder::class)->onVerified(identifierOf('17100002'));
    $students = inSchool($a, fn (): array => array_values(array_map(
        fn (array $binding): string => $binding['subject_id'],
        array_filter(app(IdentityBinder::class)->liveBindings($user), fn (array $binding): bool => $binding['kind'] === SubjectKind::Student),
    )));

    expect($students)->toHaveCount(2)
        ->and(accessIn($a, $user)->studentId)->toBe($students[0]);
});

it('derives parent from a guardian binding and student from a login-enabled student binding', function (): void {
    [$a] = twoSchools();
    [$guardian, $student, $disabled] = inSchool($a, fn (): array => [
        Guardian::factory()->withChild()->create(['phone' => '+97517100001']),
        Student::factory()->create(['phone' => '+97517100001', 'login_enabled' => true]),
        Student::factory()->create(['phone' => '+97517100001', 'login_enabled' => false]),
    ]);

    $user = app(IdentityBinder::class)->onVerified(identifierOf('17100001'));
    $access = accessIn($a, $user);

    expect(roleValues($access))->toBe(['parent', 'student'])
        ->and($access->guardianIds)->toBe([$guardian->id])
        ->and($access->studentId)->toBe($student->id)
        ->and($access->staffId)->toBeNull()
        ->and($access->can('app.children.view'))->toBeTrue()
        ->and($access->can('app.student.self'))->toBeTrue()
        ->and($disabled->id)->not->toBe($access->studentId);
});

// Controller ruling for Task 22 (ARCHITECTURE 3.12): a guardian binding makes a parent only while the guardian has a
// current link to a student of the school (S150: one who has not left, tested below). The binding stays; the role
// comes and goes with the links, per request.
it('gives no parent role to a guardian with no current link to a student', function (): void {
    [$a] = twoSchools();
    [$linked, $alone] = inSchool($a, fn (): array => [
        Guardian::factory()->withChild()->create(['email' => 'linked@example.com']),
        Guardian::factory()->create(['email' => 'alone@example.com']),
    ]);

    $parent = app(IdentityBinder::class)->onVerified(identifierOf('linked@example.com'));
    $nobody = app(IdentityBinder::class)->onVerified(identifierOf('alone@example.com'));

    $access = accessIn($a, $nobody);
    expect(roleValues($access))->toBe([])
        ->and($access->guardianIds)->toBe([])
        ->and($access->can('app.children.view'))->toBeFalse()
        ->and(inSchool($a, fn (): int => schoolLoginsCount($alone->id)))->toBe(1);

    $linkedAccess = accessIn($a, $parent);
    expect(roleValues($linkedAccess))->toBe(['parent'])->and($linkedAccess->guardianIds)->toBe([$linked->id]);

    // An ended link does not count; a current one does, at once.
    $link = inSchool($a, fn (): GuardianStudent => GuardianStudent::query()->where('guardian_id', $linked->id)->sole());
    inSchool($a, fn (): bool => $link->forceFill(['ended_at' => now(), 'ended_by_user_id' => $parent->id, 'end_reason' => 'Moved'])->save());
    expect(roleValues(accessIn($a, $parent)))->toBe([]);

    inSchool($a, fn (): GuardianStudent => GuardianStudent::factory()->create(['guardian_id' => $alone->id]));
    expect(roleValues(accessIn($a, $nobody)))->toBe(['parent']);
});

// Ruling S150 (Phase A I1): a current child is a student still at the school (status active), linked by a link that
// has not ended, the rule GuardiansWithoutEmail uses. A guardian whose only child has left holds no parent permission.
it('gives no parent role, and none of its permissions, to a guardian whose only child has left', function (): void {
    [$a] = twoSchools();
    [$guardian, $first] = inSchool($a, function (): array {
        $guardian = Guardian::factory()->create(['email' => 'pema@example.com']);
        $first = Student::factory()->create();
        GuardianStudent::factory()->create(['guardian_id' => $guardian->id, 'student_id' => $first->id]);

        return [$guardian, $first];
    });
    $user = app(IdentityBinder::class)->onVerified(identifierOf('pema@example.com'));
    $parentOnly = ['app.children.view', 'child_leave.request', 'attendance.reports.view_child', 'discipline.note.view_child', 'platform.inbox.view'];

    $access = accessIn($a, $user);
    expect(roleValues($access))->toBe(['parent'])->and($access->guardianIds)->toBe([$guardian->id]);
    foreach ($parentOnly as $permission) {
        expect($access->can($permission))->toBeTrue();
    }

    inSchool($a, fn (): bool => $first->forceFill(['status' => StudentStatus::Left])->save());

    $left = accessIn($a, $user);
    expect(roleValues($left))->toBe([])->and($left->guardianIds)->toBe([]);
    foreach ($parentOnly as $permission) {
        expect($left->can($permission))->toBeFalse();
    }

    // A second child still at the school makes them a parent again, the one who left notwithstanding.
    inSchool($a, fn (): GuardianStudent => GuardianStudent::factory()->create(['guardian_id' => $guardian->id]));
    expect(roleValues(accessIn($a, $user)))->toBe(['parent'])
        ->and(accessIn($a, $user)->guardianIds)->toBe([$guardian->id]);
});

function schoolLoginsCount(string $guardianId): int
{
    return DB::table('school_logins')->where('guardian_id', $guardianId)->count();
}

it('gives no roles in a deactivated school', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    expect(roleValues(accessIn($a, $user)))->toBe(['school_admin']);

    $a->forceFill(['is_active' => false])->save();

    expect(accessIn($a, $user)->roles)->toBe([]);
});

it('gives no student role once login_enabled is switched off', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::Student);
    expect(roleValues(accessIn($a, $user)))->toBe(['student']);

    // Switched off directly: the binding is still there, the role must still go.
    inSchool($a, fn () => Student::query()->update(['login_enabled' => false]));

    $access = accessIn($a, $user);
    expect($access->roles)->toBe([])->and($access->studentId)->toBeNull();
});

it('gives no student role once the student has left, even with the binding left in place', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::Student);

    inSchool($a, fn () => Student::query()->update(['status' => StudentStatus::Left]));

    $access = accessIn($a, $user);
    expect($access->roles)->toBe([])->and($access->studentId)->toBeNull();
});

it('gives no staff role once the staff member is archived, even with the binding left in place', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::Facilitator);

    inSchool($a, fn () => Staff::query()->update(['archived_at' => now()]));

    expect(accessIn($a, $user)->roles)->toBe([]);
});

it('must be called with the school as the current school', function (): void {
    [$a, $b] = twoSchools();
    $user = User::factory()->create();

    expect(fn () => app(SchoolAccess::class)->resolve($user, $a))->toThrow(LogicException::class);
    expect(fn () => inSchool($b, fn () => app(SchoolAccess::class)->resolve($user, $a)))->toThrow(LogicException::class);
});

it('require hands back the request\'s own access when it grants the permission, and refuses anyone else', function (): void {
    $school = School::factory()->create();
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);

    // Nobody signed in (a job, the console): refused.
    expect(fn () => AccessContext::require('ledger.period.close'))->toThrow(AuthorizationException::class);

    $access = ActsInSchool::signedIn($school, $accountant);
    expect(AccessContext::require('ledger.period.close'))->toBe($access)
        ->and(fn () => AccessContext::require('ledger.period.reopen'))->toThrow(AuthorizationException::class);

    ActsInSchool::none();
});

it('requireUser and requireAny hand back the signed-in user\'s own access, and refuse anyone else', function (): void {
    $school = School::factory()->create();
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);

    expect(fn () => AccessContext::requireUser())->toThrow(AuthorizationException::class)
        ->and(fn () => AccessContext::requireAny('ledger.period.close'))->toThrow(AuthorizationException::class);

    $access = ActsInSchool::signedIn($school, $accountant);
    expect(AccessContext::requireUser())->toBe($access)
        ->and(AccessContext::requireAny('ledger.period.reopen', 'ledger.period.close'))->toBe($access)
        ->and(fn () => AccessContext::requireAny('ledger.period.reopen'))->toThrow(AuthorizationException::class)
        ->and(fn () => AccessContext::requireAny())->toThrow(AuthorizationException::class);

    // An access bound for someone no longer signed in (a job after a request) is not theirs.
    Auth::guard('web')->forgetUser();
    expect(fn () => AccessContext::requireUser())->toThrow(AuthorizationException::class);

    ActsInSchool::none();
});

/** A user whose one staff record in $school holds only a custom role granted people.student.view. */
function customRoleHolder(School $school, string $email): User
{
    inSchool($school, function () use ($email): void {
        $role = SchoolRole::factory()->create(['name' => 'Website editor']);
        SchoolRolePermission::factory()->create(['role_id' => $role->id, 'permission' => 'people.student.view', 'granted' => true]);
        SchoolRolePermission::factory()->create(['role_id' => $role->id, 'permission' => 'people.staff.view', 'granted' => false]);
        StaffRole::factory()->forRole($role)->create(['staff_id' => Staff::factory()->create(['email' => $email])->id]);
    });

    return app(IdentityBinder::class)->onVerified(identifierOf($email));
}

it('treats a person whose only role is custom as staff, with exactly that role\'s ticks', function (): void {
    [$a] = twoSchools();
    $user = customRoleHolder($a, 'editor@example.com');
    $staff = inSchool($a, fn (): Staff => Staff::query()->where('email', 'editor@example.com')->sole());

    $access = accessIn($a, $user);
    expect($access->roles)->toBe([])
        ->and($access->hasAnyRole())->toBeTrue()
        ->and($access->isStaff())->toBeTrue()
        ->and($access->isSupportOnly())->toBeFalse()
        ->and($access->staffId)->toBe($staff->id)
        ->and($access->can('people.student.view'))->toBeTrue()
        ->and($access->can('people.staff.view'))->toBeFalse();
});

it('gives a custom role held by an archived staff record nothing', function (): void {
    [$a] = twoSchools();
    $user = customRoleHolder($a, 'archived-editor@example.com');
    inSchool($a, fn () => Staff::query()->update(['archived_at' => now()]));

    $access = accessIn($a, $user);
    expect($access->roles)->toBe([])
        ->and($access->hasAnyRole())->toBeFalse()
        ->and($access->isStaff())->toBeFalse()
        ->and($access->staffId)->toBeNull()
        ->and($access->can('people.student.view'))->toBeFalse();
});
