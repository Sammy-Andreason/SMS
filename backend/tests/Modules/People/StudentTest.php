<?php

declare(strict_types=1);

use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Models\Student;
use App\Modules\People\Support\CidHasher;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Http\FieldError;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * @param  array<string, mixed>  $data
 */
function saveStudent(School $school, array $data, ?Student $student = null): Student
{
    return inSchool($school, fn (): Student => app(SaveStudent::class)->handle($data, $student));
}

/**
 * @param  array<string, mixed>  $data
 */
function studentFieldError(School $school, array $data, ?Student $student = null): ?FieldError
{
    try {
        saveStudent($school, $data, $student);
    } catch (FieldError $e) {
        return $e;
    }

    return null;
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function pema(array $extra = []): array
{
    return ['first_name' => 'Pema', 'last_name' => 'Dorji', 'admission_no' => 'A-001', ...$extra];
}

function hasStudentRole(School $school, User $user): bool
{
    return inSchool($school, fn (): bool => app(SchoolAccess::class)->resolve($user, $school)->has(Role::Student));
}

it('stores CID encrypted and finds duplicates by blind index within the school', function (): void {
    [$a] = twoSchools();

    $student = saveStudent($a, pema(['cid' => ' 115 0100 1234 ']));

    $row = inSchool($a, fn (): array => dbRow('select cid_encrypted, cid_hash from students where id = ?', [$student->id]));
    expect($row['cid_encrypted'])->toBeString()
        ->and(str_contains(is_string($row['cid_encrypted']) ? $row['cid_encrypted'] : '', '11501001234'))->toBeFalse()
        ->and($row['cid_hash'])->toBe(CidHasher::hash('11501001234'))
        ->and(CidHasher::hash('115 0100 1234'))->toBe(CidHasher::hash('11501001234'))
        ->and(inSchool($a, fn (): ?string => Student::query()->find($student->id)?->cid))->toBe('11501001234')
        // Never serialised.
        ->and(array_keys($student->toArray()))->not->toContain('cid_encrypted', 'cid_hash', 'cid');

    // The same CID (however it is spaced) on another student of the school is refused, without echoing it.
    $error = studentFieldError($a, pema(['admission_no' => 'A-002', 'cid' => '11501001234']));
    expect($error?->field)->toBe('cid')
        ->and($error?->messageKey)->toBe('people.student.cid_taken')
        ->and(str_contains((string) $error?->getMessage(), '1234'))->toBeFalse()
        ->and(inSchool($a, fn (): int => Student::query()->count()))->toBe(1);

    // Saving the student again with the same CID is not a duplicate of itself.
    expect(saveStudent($a, ['cid' => '11501001234'], $student)->id)->toBe($student->id);

    // The database refuses the duplicate too.
    inSchool($a, function (): void {
        expect(fn () => DB::transaction(fn () => Student::factory()->create(['cid' => '11501001234'])))
            ->toThrow(QueryException::class);
    });
});

it('keeps a plaintext CID out of the audit row', function (): void {
    [$a] = twoSchools();

    $student = saveStudent($a, pema(['cid' => '11501001234']));
    saveStudent($a, ['cid' => '11509998887'], $student);

    $audit = inSchool($a, fn (): array => dbStrings("select coalesce(\"before\"::text, '') || coalesce(\"after\"::text, '') from audit_events where subject_id = ?", [$student->id]));
    expect($audit)->toHaveCount(2);
    foreach ($audit as $json) {
        expect(str_contains($json, '11501001234'))->toBeFalse()
            ->and(str_contains($json, '11509998887'))->toBeFalse()
            ->and(str_contains($json, '[redacted]'))->toBeTrue();
    }
});

it('refuses to hash a CID without its own key', function (): void {
    config(['identity.cid_hmac_key' => '']);

    expect(fn () => CidHasher::hash('11501001234'))->toThrow(RuntimeException::class);

    try {
        CidHasher::hash('11501001234');
    } catch (RuntimeException $e) {
        expect(str_contains($e->getMessage(), '11501001234'))->toBeFalse();
    }
});

it('allows the same admission_no and the same CID in two different schools', function (): void {
    [$a, $b] = twoSchools();

    $inA = saveStudent($a, pema(['cid' => '11501001234']));
    $inB = saveStudent($b, pema(['cid' => '11501001234']));

    expect($inA->id)->not->toBe($inB->id)
        ->and(inSchool($b, fn (): int => Student::query()->where('admission_no', 'A-001')->count()))->toBe(1);

    // Within one school the admission number is unique.
    expect(studentFieldError($a, pema(['first_name' => 'Karma']))?->field)->toBe('admission_no');
});

it('refuses login_enabled without a student contact', function (): void {
    [$a] = twoSchools();

    $error = studentFieldError($a, pema(['login_enabled' => true]));
    expect($error?->field)->toBe('login_enabled')
        ->and(__($error->messageKey ?? ''))->not->toBe($error?->messageKey);

    // With a phone it is allowed; taking the phone away again is not.
    $student = saveStudent($a, pema(['login_enabled' => true, 'phone' => '17 00 00 11']));
    expect($student->login_enabled)->toBeTrue()
        ->and(studentFieldError($a, ['phone' => ''], $student)?->field)->toBe('login_enabled')
        ->and(inSchool($a, fn (): ?string => Student::query()->find($student->id)?->phone))->toBe('+97517000011');
});

it('binds a student login only when login_enabled', function (): void {
    [$a] = twoSchools();

    $student = saveStudent($a, pema(['email' => 'pema@example.com']));
    $user = app(IdentityBinder::class)->onVerified(identifierOf('pema@example.com'));
    expect(bindingsIn($a))->toBe([]);

    saveStudent($a, ['login_enabled' => true], $student);
    expect(bindingsIn($a))->toBe([['user_id' => $user->id, 'kind' => 'student', 'subject_id' => $student->id, 'matched_on' => 'email']])
        ->and(hasStudentRole($a, $user))->toBeTrue();

    saveStudent($a, ['login_enabled' => false], $student);
    expect(bindingsIn($a))->toBe([]);
});

it('a student whose status becomes left loses the student role/login', function (): void {
    [$a] = twoSchools();

    $student = saveStudent($a, pema(['email' => 'pema@example.com', 'login_enabled' => true]));
    $user = app(IdentityBinder::class)->onVerified(identifierOf('pema@example.com'));
    expect(bindingsIn($a))->toHaveCount(1)
        ->and(hasStudentRole($a, $user))->toBeTrue();

    saveStudent($a, ['status' => 'left'], $student);

    expect(bindingsIn($a))->toBe([])
        ->and(hasStudentRole($a, $user))->toBeFalse();
});
