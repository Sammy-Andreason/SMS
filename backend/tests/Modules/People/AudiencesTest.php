<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\SubjectKind;
use App\Platform\Notifications\Contracts\Audiences;
use App\Platform\Notifications\Recipient;

/**
 * The recipients as [kind, id, email].
 *
 * @param  list<Recipient>  $recipients
 * @return list<array{0: string, 1: string, 2: string|null}>
 */
function audienceRows(array $recipients): array
{
    return array_map(fn (Recipient $to): array => [$to->kind, $to->id, $to->email], $recipients);
}

it('lists current guardians, then the student only with a login', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $student = Student::factory()->create();
        $mother = Guardian::factory()->create(['name' => 'Zangmo', 'email' => 'zangmo@example.com']);
        $father = Guardian::factory()->create(['name' => 'Dorji', 'email' => 'dorji@example.com']);
        // The primary guardian comes first, then the others by name.
        GuardianStudent::factory()->create(['guardian_id' => $father->id, 'student_id' => $student->id, 'is_primary' => false]);
        GuardianStudent::factory()->create(['guardian_id' => $mother->id, 'student_id' => $student->id, 'is_primary' => true]);
        // Another student's guardian is not this student's family.
        Guardian::factory()->withChild()->create();

        $audiences = app(Audiences::class);
        expect(audienceRows($audiences->familyOf($student->id)))->toBe([
            ['guardian', $mother->id, 'zangmo@example.com'],
            ['guardian', $father->id, 'dorji@example.com'],
        ]);

        bindLogin(SubjectKind::Student, $student->id);

        expect(audienceRows($audiences->familyOf($student->id)))->toBe([
            ['guardian', $mother->id, 'zangmo@example.com'],
            ['guardian', $father->id, 'dorji@example.com'],
            ['student', $student->id, null],
        ]);
    });
});

it('leaves out an ended link and an archived staff member', function (): void {
    [$a, $b] = twoSchools();

    [$student, $staff, $archived] = inSchool($a, function (): array {
        $student = Student::factory()->create();
        $current = Guardian::factory()->create(['email' => 'pema@example.com']);
        $former = Guardian::factory()->create(['email' => 'former@example.com']);
        GuardianStudent::factory()->create(['guardian_id' => $current->id, 'student_id' => $student->id]);
        GuardianStudent::factory()->create([
            'guardian_id' => $former->id, 'student_id' => $student->id,
            'ended_at' => now(), 'ended_by_user_id' => User::factory()->create()->id, 'end_reason' => 'Moved away',
        ]);

        return [
            $student,
            Staff::factory()->create(['email' => 'tashi@example.com']),
            Staff::factory()->create(['archived_at' => now()]),
        ];
    });

    inSchool($a, function () use ($student, $staff, $archived): void {
        $audiences = app(Audiences::class);

        expect(array_column(audienceRows($audiences->familyOf($student->id)), 2))->toBe(['pema@example.com'])
            ->and(audienceRows(array_filter([$audiences->staff($staff->id)])))->toBe([['staff', $staff->id, 'tashi@example.com']])
            ->and($audiences->staff($archived->id))->toBeNull();
    });

    // Another school sees neither the family nor the staff member.
    inSchool($b, function () use ($student, $staff): void {
        expect(app(Audiences::class)->familyOf($student->id))->toBe([])
            ->and(app(Audiences::class)->staff($staff->id))->toBeNull();
    });
});

it('lists the not-archived principals by name', function (): void {
    [$a, $b] = twoSchools();

    inSchool($b, fn () => StaffRole::factory()->create(['role' => Role::Principal]));

    inSchool($a, function (): void {
        $sonam = Staff::factory()->create(['name' => 'Sonam', 'email' => 'sonam@example.com']);
        $deki = Staff::factory()->create(['name' => 'Deki', 'email' => 'deki@example.com']);
        $gone = Staff::factory()->create(['name' => 'Ugyen', 'archived_at' => now()]);
        $facilitator = Staff::factory()->create(['name' => 'Karma']);
        foreach ([$sonam, $deki, $gone] as $staff) {
            StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => Role::Principal]);
        }
        StaffRole::factory()->create(['staff_id' => $facilitator->id, 'role' => Role::Facilitator]);

        expect(audienceRows(app(Audiences::class)->principals()))->toBe([
            ['staff', $deki->id, 'deki@example.com'],
            ['staff', $sonam->id, 'sonam@example.com'],
        ]);
    });
});
