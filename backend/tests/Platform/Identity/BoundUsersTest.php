<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Platform\Identity\BoundUsers;
use App\Platform\Identity\SubjectKind;

it('lists the users bound to a guardian, staff or student record in this school only', function (): void {
    [$a, $b] = twoSchools();

    [$guardian, $staff, $student, $pema, $tashi, $karma] = inSchool($a, function (): array {
        $guardian = Guardian::factory()->create();
        $staff = Staff::factory()->create();
        $student = Student::factory()->create();

        return [
            $guardian, $staff, $student,
            bindLogin(SubjectKind::Guardian, $guardian->id),
            bindLogin(SubjectKind::Staff, $staff->id),
            bindLogin(SubjectKind::Student, $student->id),
        ];
    });

    // The same user bound to a guardian in school B is not one of A's.
    $otherGuardian = inSchool($b, function () use ($pema): Guardian {
        $guardian = Guardian::factory()->create();
        bindLogin(SubjectKind::Guardian, $guardian->id, $pema);

        return $guardian;
    });

    inSchool($a, function () use ($guardian, $staff, $student, $pema, $tashi, $karma, $otherGuardian): void {
        $bound = app(BoundUsers::class);

        expect($bound->of(SubjectKind::Guardian, $guardian->id))->toBe([$pema->id])
            ->and($bound->of(SubjectKind::Staff, $staff->id))->toBe([$tashi->id])
            ->and($bound->of(SubjectKind::Student, $student->id))->toBe([$karma->id])
            // The kind matters: a staff id asked as a guardian finds nobody.
            ->and($bound->of(SubjectKind::Guardian, $staff->id))->toBe([])
            ->and($bound->of(SubjectKind::Guardian, $otherGuardian->id))->toBe([]);
    });
});

it('answers has() false for a record with no login and for another school\'s record', function (): void {
    [$a, $b] = twoSchools();

    $guardian = inSchool($a, function (): Guardian {
        $guardian = Guardian::factory()->create();
        bindLogin(SubjectKind::Guardian, $guardian->id);

        return $guardian;
    });
    $unbound = inSchool($a, fn (): Student => Student::factory()->create());

    expect(inSchool($a, fn (): bool => app(BoundUsers::class)->has(SubjectKind::Guardian, $guardian->id)))->toBeTrue()
        ->and(inSchool($a, fn (): bool => app(BoundUsers::class)->has(SubjectKind::Student, $unbound->id)))->toBeFalse()
        ->and(inSchool($b, fn (): bool => app(BoundUsers::class)->has(SubjectKind::Guardian, $guardian->id)))->toBeFalse()
        ->and(inSchool($b, fn (): array => app(BoundUsers::class)->of(SubjectKind::Guardian, $guardian->id)))->toBe([]);
});
