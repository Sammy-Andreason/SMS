<?php

declare(strict_types=1);

use App\Modules\People\Actions\LinkGuardian;
use App\Modules\People\Actions\SaveGuardian;
use App\Modules\People\GuardianContactMismatch;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Platform\Http\FieldError;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * @param  array<string, mixed>  $data
 */
function saveGuardian(School $school, array $data, ?Guardian $guardian = null): Guardian
{
    return inSchool($school, fn (): Guardian => app(SaveGuardian::class)->handle($data, $guardian));
}

/**
 * @param  array<string, mixed>  $data
 */
function guardianError(School $school, array $data, ?Guardian $guardian = null): ?FieldError
{
    try {
        saveGuardian($school, $data, $guardian);
    } catch (FieldError $e) {
        return $e;
    }

    return null;
}

it('reuses a guardian with the same phone for a sibling', function (): void {
    [$a] = twoSchools();

    $mother = saveGuardian($a, ['name' => 'Dechen Wangmo', 'phone' => '17 11 22 33', 'relation' => 'mother']);
    $again = saveGuardian($a, ['name' => 'Dechen W.', 'phone' => '+97517112233', 'email' => 'Dechen@Example.com']);

    expect($again->id)->toBe($mother->id)
        ->and(inSchool($a, fn (): int => Guardian::query()->count()))->toBe(1);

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

        expect(fn () => DB::transaction(fn () => Guardian::factory()->create(['phone' => '+97517112233'])))
            ->toThrow(QueryException::class)
            ->and(fn () => DB::transaction(fn () => Guardian::factory()->create(['email' => 'one@example.com'])))
            ->toThrow(QueryException::class);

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
        expect(fn () => DB::transaction(fn () => GuardianStudent::factory()->create(['guardian_id' => $guardian->id, 'student_id' => $first->id])))
            ->toThrow(QueryException::class);
    });
});
