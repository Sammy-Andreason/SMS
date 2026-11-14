<?php

declare(strict_types=1);

use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\LinkGuardian;
use App\Modules\People\Actions\SaveGuardian;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Identity\IdentityBinder;
use Carbon\CarbonImmutable;

/**
 * Rules the student screens rely on (Task 14.1): the student row locked first when leaving (N2), an enrolment
 * dated inside its year, one primary guardian per student (M11), an update that collides at the database (M10),
 * and a guardian's parent role outliving their children's places.
 */

/** @return array{year: AcademicYear, a: Section} a current 2026 year with V-A, in the current school */
function rulesYear(): array
{
    $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
    $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);

    return ['year' => $year, 'a' => Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $five->id, 'name' => 'A'])];
}

it('locks the student row before its enrolment when the student leaves, so an enrolment cannot slip past (N2)', function (): void {
    [$a] = twoSchools();

    [$student, $locks] = inSchool($a, function (): array {
        $s = rulesYear();
        $student = Student::factory()->create();
        app(EnrolStudent::class)->handle($student, $s['a'], CarbonImmutable::parse('2026-03-01'));

        return [$student, lockingSelects(fn () => app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-06-01'], $student))];
    });

    // A no-key-update lock: EnrolStudent's share lock waits for it, PromoteYear's foreign-key locks do not.
    expect($locks[0] ?? '')->toContain('from "students"')
        ->and($locks[0] ?? '')->toContain('for no key update')
        ->and(inSchool($a, fn (): ?string => $student->fresh()?->status->value))->toBe('left');
});

it('refuses an enrolment dated outside the section\'s academic year', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $s = rulesYear();

        foreach (['2026-02-28', '2026-12-16'] as $outside) {
            expect(refusedWith(fn () => app(EnrolStudent::class)->handle(Student::factory()->create(), $s['a'], CarbonImmutable::parse($outside))))
                ->toBe('joined_on|people.enrolment.date_outside_year');
        }

        // The first and the last day are inside.
        foreach (['2026-03-01', '2026-12-15'] as $inside) {
            expect(app(EnrolStudent::class)->handle(Student::factory()->create(), $s['a'], CarbonImmutable::parse($inside))->joined_on->toDateString())->toBe($inside);
        }
    });
});

it('keeps one primary guardian per student: a new primary takes over, and the database refuses two (M11)', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $student = Student::factory()->create();
        $sibling = Student::factory()->create();
        $mother = Guardian::factory()->create();
        $father = Guardian::factory()->create();
        $link = app(LinkGuardian::class);

        $link->handle($mother, $student, true);
        $link->handle($mother, $sibling, true);
        $link->handle($father, $student, true);

        $primaries = fn (Student $of): array => GuardianStudent::query()->where('student_id', $of->id)->where('is_primary', true)->pluck('guardian_id')->all();
        expect($primaries($student))->toBe([$father->id])
            // Only that student's: the sibling keeps the mother.
            ->and($primaries($sibling))->toBe([$mother->id])
            // The demotion is a model write, so it is audited.
            ->and(dbStrings("select action from audit_events where subject_type = 'people.guardian_student' and action = 'people.guardian_student.updated'"))->toHaveCount(1);

        // Linked again without saying: left as it is.
        $link->handle($father, $student);
        expect($primaries($student))->toBe([$father->id]);

        expectViolation(fn () => GuardianStudent::factory()->create(['student_id' => $student->id, 'guardian_id' => Guardian::factory()->create()->id, 'is_primary' => true]),
            'guardian_students_school_id_student_id_primary_unique');
    });
});

it('answers an update that collides with another guardian at the database as a contact mismatch (M10)', function (): void {
    [$a] = twoSchools();
    $guardian = saveGuardian($a, ['name' => 'Karma', 'phone' => '17112233']);

    // Another save takes the number between SaveGuardian's check and its write.
    inSchool($a, function (): void {
        $raced = false;
        Guardian::updating(function () use (&$raced): void {
            if (! $raced) {
                $raced = true;
                Guardian::factory()->create(['phone' => '+97517998877']);
            }
        });
    });

    $error = guardianError($a, ['phone' => '17998877'], $guardian);

    expect($error?->field.'|'.$error?->messageKey)->toBe('phone|people.guardian.contact_mismatch')
        // Rolled back: the guardian keeps the old number, and the racing row went with the transaction.
        ->and(inSchool($a, fn (): ?string => Guardian::query()->find($guardian->id)?->phone))->toBe('+97517112233');
});

it('keeps a guardian\'s parent role when their only child leaves: the role follows the guardian record', function (): void {
    [$a] = twoSchools();
    $parent = inSchool($a, function () {
        $guardian = app(SaveGuardian::class)->handle(['name' => 'Sonam', 'phone' => '17445566']);
        $student = Student::factory()->create();
        app(LinkGuardian::class)->handle($guardian, $student, true);

        return [$guardian, $student];
    });
    $user = app(IdentityBinder::class)->onVerified(identifierOf('17445566'));
    $isParent = fn (): bool => inSchool($a, fn (): bool => app(SchoolAccess::class)->resolve($user, $a)->has(Role::Parent));
    expect($isParent())->toBeTrue();

    saveStudent($a, ['status' => 'left'], $parent[1]);

    expect($isParent())->toBeTrue()
        ->and(bindingsIn($a))->toContain(['user_id' => $user->id, 'kind' => 'guardian', 'subject_id' => $parent[0]->id, 'matched_on' => 'phone']);
});

it('never serialises the allergy flag', function (): void {
    [$a] = twoSchools();
    $student = inSchool($a, fn (): Student => Student::factory()->create(['has_allergy_note' => true]));

    expect($student->toArray())->not->toHaveKey('has_allergy_note')
        ->and($student->hasAllergyNote())->toBeTrue();
});
