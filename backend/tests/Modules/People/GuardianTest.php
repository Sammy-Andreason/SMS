<?php

declare(strict_types=1);

use App\Modules\People\Actions\LinkGuardian;
use App\Modules\People\Actions\SaveGuardian;
use App\Modules\People\Actions\SaveStudentGuardians;
use App\Modules\People\GuardianContactMismatch;
use App\Modules\People\GuardianReuse;
use App\Modules\People\GuardianReuseToConfirm;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Tenancy\Models\School;

it('reuses a guardian with the same phone for a sibling', function (): void {
    [$a] = twoSchools();

    // A guardian stored before every parent had an email (A4): the sibling's save gives it one.
    $mother = inSchool($a, fn (): Guardian => Guardian::factory()->create(['name' => 'Dechen Wangmo', 'phone' => '+97517112233', 'email' => null, 'relation' => 'mother']));
    $again = saveGuardian($a, ['name' => 'Dechen W.', 'phone' => '+97517112233', 'email' => 'Dechen@Example.com']);

    expect($again->id)->toBe($mother->id)
        ->and(inSchool($a, fn (): int => Guardian::query()->count()))->toBe(1)
        // How the caller (the add-guardian screen) tells a reused record from a new one.
        ->and($mother->wasRecentlyCreated)->toBeTrue()
        ->and($again->wasRecentlyCreated)->toBeFalse();

    $stored = inSchool($a, fn (): ?Guardian => Guardian::query()->find($mother->id));
    // The school's existing record keeps its name; the missing email is filled in, normalised.
    expect($stored?->name)->toBe('Dechen Wangmo')
        ->and($stored?->relation)->toBe('mother')
        ->and($stored?->phone)->toBe('+97517112233')
        ->and($stored?->email)->toBe('dechen@example.com');

    // A login proven for that email now reaches the reused guardian.
    $user = app(IdentityBinder::class)->onVerified(identifierOf('dechen@example.com'));
    expect(bindingsIn($a))->toContain(['user_id' => $user->id, 'kind' => 'guardian', 'subject_id' => $mother->id, 'matched_on' => 'email']);
});

it('rejects a second guardian with the same phone at the database', function (): void {
    [$a, $b] = twoSchools();

    inSchool($a, function (): void {
        Guardian::factory()->create(['phone' => '+97517112233', 'email' => 'one@example.com']);

        expectViolation(fn () => Guardian::factory()->create(['phone' => '+97517112233']), 'guardians_school_id_phone_unique');
        expectViolation(fn () => Guardian::factory()->create(['email' => 'one@example.com']), 'guardians_school_id_email_unique');
        // The two indexes SaveGuardian answers as a contact mismatch when a racing save reaches them.
        expect(SaveGuardian::CONTACT_INDEXES)->toBe(['guardians_school_id_phone_unique', 'guardians_school_id_email_unique']);

        // Guardians with no phone or no email do not collide.
        Guardian::factory()->count(2)->create();
        expect(Guardian::query()->count())->toBe(3);
    });

    // Another school may hold the same contacts.
    expect(inSchool($b, fn (): Guardian => Guardian::factory()->create(['phone' => '+97517112233', 'email' => 'one@example.com']))->exists)->toBeTrue();
});

it('raises GuardianContactMismatch when phone and email point at different guardians', function (): void {
    [$a] = twoSchools();
    saveGuardian($a, ['name' => 'Mother', 'phone' => '17112233', 'email' => 'mother@example.com']);
    $father = saveGuardian($a, ['name' => 'Father', 'phone' => '17445566', 'email' => 'father@example.com']);

    $error = guardianError($a, ['name' => 'X', 'phone' => '17112233', 'email' => 'father@example.com']);
    expect($error)->toBeInstanceOf(GuardianContactMismatch::class)
        ->and($error?->field)->toBe('phone')
        ->and(__($error->messageKey ?? ''))->not->toBe($error?->messageKey);

    // The phone's guardian has another email.
    expect(guardianError($a, ['name' => 'X', 'phone' => '17112233', 'email' => 'someone@example.com']))->toBeInstanceOf(GuardianContactMismatch::class);

    // Editing a guardian onto another guardian's phone is refused the same way.
    expect(guardianError($a, ['phone' => '17112233'], $father))->toBeInstanceOf(GuardianContactMismatch::class);

    expect(inSchool($a, fn (): int => Guardian::query()->count()))->toBe(2);
});

it('links a guardian to two students once each', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $guardian = Guardian::factory()->create(['phone' => '+97517112233']);
        [$first, $second] = Student::factory()->count(2)->create()->all();

        $link = app(LinkGuardian::class)->handle($guardian, $first, true);
        expect(app(LinkGuardian::class)->handle($guardian, $first, true)->id)->toBe($link->id);
        app(LinkGuardian::class)->handle($guardian, $second);

        expect(GuardianStudent::query()->where('guardian_id', $guardian->id)->count())->toBe(2)
            ->and($link->is_primary)->toBeTrue()
            ->and($guardian->students()->pluck('students.id')->sort()->values()->all())->toBe(collect([$first->id, $second->id])->sort()->values()->all())
            ->and($first->guardians()->pluck('guardians.id')->all())->toBe([$guardian->id]);

        // The database allows each pair once.
        expectViolation(fn () => GuardianStudent::factory()->create(['guardian_id' => $guardian->id, 'student_id' => $first->id]), 'guardian_students_school_id_guardian_id_student_id_unique');
    });
});

it('ends the old login binding when a guardian\'s contact is changed or cleared', function (): void {
    [$a] = twoSchools();

    $guardian = saveGuardian($a, ['name' => 'Dechen Wangmo', 'phone' => '17112233', 'email' => 'dechen@example.com']);
    $user = app(IdentityBinder::class)->onVerified(identifierOf('dechen@example.com'));
    $byPhone = app(IdentityBinder::class)->onVerified(identifierOf('17112233'));
    $binding = fn (string $userId, string $on): array => ['user_id' => $userId, 'kind' => 'guardian', 'subject_id' => $guardian->id, 'matched_on' => $on];
    expect(bindingsIn($a))->toContain($binding($user->id, 'email'), $binding($byPhone->id, 'phone'));

    // Changed: the login proven for the old email no longer reaches this record.
    saveGuardian($a, ['email' => 'new@example.com'], $guardian);
    expect(bindingsIn($a))->not->toContain($binding($user->id, 'email'))
        ->and(bindingsIn($a))->toContain($binding($byPhone->id, 'phone'));

    // Cleared: nor does the one proven for the phone.
    saveGuardian($a, ['phone' => ''], $guardian);
    expect(bindingsIn($a))->toBe([]);
});

it('refuses a guardian name or relation longer than 255 characters', function (): void {
    [$a] = twoSchools();

    expect(guardianError($a, ['name' => str_repeat('a', 256), 'phone' => '17112233'])?->field)->toBe('name')
        ->and(guardianError($a, ['name' => 'Dechen', 'phone' => '17112233', 'relation' => str_repeat('a', 256)])?->field)->toBe('relation')
        ->and(inSchool($a, fn (): int => Guardian::query()->count()))->toBe(0);
});

it('asks before linking a guardian the school already has, unless told to accept the reuse', function (): void {
    [$a] = twoSchools();
    $known = saveGuardian($a, ['name' => 'Dechen Wangmo', 'phone' => '17112233', 'email' => 'dechen@example.com']);
    [$asked, $accepted] = inSchool($a, fn (): array => [Student::factory()->create(), Student::factory()->create()]);

    // Ask (the default, the add-student form's O8): refused with the guardian to confirm, nothing linked.
    $refusal = null;
    try {
        inSchool($a, fn () => app(SaveStudentGuardians::class)->handle($asked, ['mother' => ['name' => 'Dechen', 'phone' => '17112233']]));
    } catch (GuardianReuseToConfirm $e) {
        $refusal = $e;
    }
    expect($refusal?->guardianId)->toBe($known->id)
        ->and(inSchool($a, fn (): int => GuardianStudent::query()->where('student_id', $asked->id)->count()))->toBe(0);

    // Accept (the import): linked straight away.
    $saved = inSchool($a, fn (): array => app(SaveStudentGuardians::class)->handle($accepted, ['mother' => ['name' => 'Dechen', 'phone' => '17112233']], 'mother', [], GuardianReuse::Accept));
    expect($saved['mother']->id)->toBe($known->id)
        ->and(inSchool($a, fn (): string => GuardianStudent::query()->where('student_id', $accepted->id)->sole()->guardian_id))->toBe($known->id);

    // Accepting never lets one person fill two slots.
    $twice = inSchool($a, fn () => Student::factory()->create());
    expect(refusedWith(fn () => inSchool($a, fn () => app(SaveStudentGuardians::class)->handle($twice, [
        'father' => ['name' => 'Dechen', 'phone' => '17112233'],
        'mother' => ['name' => 'Dechen', 'phone' => '17112233'],
    ], null, [], GuardianReuse::Accept))))->toBe('guardians.mother.phone|people.guardian.same_as_other_slot');
});
