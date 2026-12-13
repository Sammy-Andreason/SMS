<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\People\Queries\GuardiansWithoutEmail;
use App\Modules\People\StudentStatus;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Tests\Support\ActsInSchool;

afterEach(function (): void {
    ActsInSchool::none();
});

/**
 * In $school: a guardian named $name with no email, linked to a new student named $child.
 *
 * @param  array<string, mixed>  $student  the student's attributes beyond the name
 * @return array{guardian: Guardian, student: Student, link: GuardianStudent}
 */
function noEmailParent(School $school, string $name, string $child, array $student = []): array
{
    return inSchool($school, function () use ($name, $child, $student): array {
        [$first, $last] = explode(' ', $child);
        $guardian = Guardian::factory()->create(['name' => $name]);
        $pupil = Student::factory()->create(['first_name' => $first, 'last_name' => $last, ...$student]);
        $link = GuardianStudent::factory()->create(['guardian_id' => $guardian->id, 'student_id' => $pupil->id]);

        return ['guardian' => $guardian, 'student' => $pupil, 'link' => $link];
    });
}

it('lists guardians with no email and a current child, and not those whose links ended', function (): void {
    [$a] = twoSchools();
    $karma = noEmailParent($a, 'Karma Dorji', 'Pema Dorji');
    // A second current child of the same parent is listed on the same row.
    inSchool($a, fn (): GuardianStudent => GuardianStudent::factory()->create([
        'guardian_id' => $karma['guardian']->id,
        'student_id' => Student::factory()->create(['first_name' => 'Tashi', 'last_name' => 'Dorji'])->id,
    ]));
    $ended = noEmailParent($a, 'Ended Parent', 'Ugyen Lhamo');
    $endedBy = User::factory()->create();
    inSchool($a, fn (): bool => $ended['link']->forceFill(['ended_at' => now(), 'ended_by_user_id' => $endedBy->id, 'end_reason' => 'Moved away'])->save());
    noEmailParent($a, 'Left Parent', 'Sonam Choden', ['status' => StudentStatus::Left]);
    inSchool($a, fn (): GuardianStudent => GuardianStudent::factory()->create([
        'guardian_id' => Guardian::factory()->create(['name' => 'Has Email', 'email' => 'has@example.com'])->id,
    ]));
    inSchool($a, fn (): Guardian => Guardian::factory()->create(['name' => 'No Child']));
    $dechen = noEmailParent($a, 'Dechen Wangmo', 'Kinley Wangmo');
    // Her child who left is not listed beside the one still at the school.
    inSchool($a, fn (): GuardianStudent => GuardianStudent::factory()->create([
        'guardian_id' => $dechen['guardian']->id,
        'student_id' => Student::factory()->create(['first_name' => 'Yeshi', 'last_name' => 'Wangmo', 'status' => StudentStatus::Left])->id,
    ]));

    // Ordered by name.
    expect(inSchool($a, fn (): array => GuardiansWithoutEmail::query()->pluck('name')->all()))->toBe(['Dechen Wangmo', 'Karma Dorji']);

    $admin = ActsInSchool::setupAdmin($a);
    http()->actingAs($admin, 'web');
    $edit = "/s/{$a->slug}/students/{$karma['student']->id}/edit?tab=parents";

    http()->get("/s/{$a->slug}/people/guardians/no-email")->assertOk()
        ->assertSee(__('people.guardians_no_email.title'))
        ->assertSeeInOrder(['Dechen Wangmo', 'Kinley Wangmo', 'Karma Dorji', 'Pema Dorji', 'Tashi Dorji'])
        ->assertSee($edit, false)
        ->assertSee("/s/{$a->slug}/students/{$dechen['student']->id}/edit?tab=parents", false)
        ->assertDontSee('Ended Parent')
        ->assertDontSee('Left Parent')
        ->assertDontSee('Yeshi Wangmo')
        ->assertDontSee('Has Email')
        ->assertDontSee('No Child');

    // The office finds the screen from the menu.
    http()->get("/s/{$a->slug}/students")->assertOk()->assertSee(__('people.nav.guardians_no_email'));
});

it('refuses the list to a facilitator', function (): void {
    [$a] = twoSchools();
    noEmailParent($a, 'Karma Dorji', 'Pema Dorji');
    $facilitator = ActsInSchool::userWithRole($a, Role::Facilitator);
    http()->actingAs($facilitator, 'web');

    http()->get("/s/{$a->slug}/people/guardians/no-email")->assertForbidden();
    // Nor is it on their menu.
    http()->get("/s/{$a->slug}/students")->assertOk()->assertDontSee(__('people.nav.guardians_no_email'));
});

it('never shows another school\'s guardians', function (): void {
    [$a, $b] = twoSchools();
    noEmailParent($a, 'Karma Dorji', 'Pema Dorji');
    noEmailParent($b, 'Other School Parent', 'Other Child');

    expect(inSchool($a, fn (): array => GuardiansWithoutEmail::query()->pluck('name')->all()))->toBe(['Karma Dorji']);

    http()->actingAs(ActsInSchool::setupAdmin($a), 'web');
    http()->get("/s/{$a->slug}/people/guardians/no-email")->assertOk()
        ->assertSee('Karma Dorji')
        ->assertDontSee('Other School Parent')
        ->assertDontSee('Other Child');
});
