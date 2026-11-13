<?php

declare(strict_types=1);

use App\Modules\People\Actions\ChangeClass;
use App\Modules\People\Actions\ChangeSection;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\ReadmitStudent;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Actions\VoidEnrolment;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\People\PeopleServiceProvider;
use App\Modules\People\StudentStatus;
use App\Modules\People\Support\CidHasher;
use App\Modules\School\Actions\VoidSection;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Http\FieldError;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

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
        expectViolation(fn () => Student::factory()->create(['cid' => '11501001234']), 'students_school_id_cid_hash_unique');
        expectViolation(fn () => Student::factory()->create(['admission_no' => 'A-001']), 'students_school_id_admission_no_unique');
    });
});

it('names the field of the unique index that refused a racing save', function (): void {
    // The check inside the transaction answers first; these speak only when two saves pass it at once. The SQL
    // of a student insert lists cid_hash whichever index refuses, so the index name is what decides.
    $field = fn (?string $constraint): ?string => SaveStudent::fieldErrorFor($constraint)?->field;

    expect($field('students_school_id_admission_no_unique'))->toBe('admission_no')
        ->and($field('students_school_id_cid_hash_unique'))->toBe('cid')
        ->and(SaveStudent::fieldErrorFor('students_school_id_cid_hash_unique')?->messageKey)->toBe('people.student.cid_taken')
        ->and($field('students_school_id_id_unique'))->toBeNull()
        ->and($field(null))->toBeNull();
});

it('takes a CID as free text of at most 32 characters, and clears it when blank', function (): void {
    [$a] = twoSchools();

    // Not only Bhutanese 11-digit numbers: a passport or a work permit is stored as typed, spaces removed.
    $student = saveStudent($a, pema(['cid' => '  G 1234567-B ']));
    expect(inSchool($a, fn (): ?string => Student::query()->find($student->id)?->cid))->toBe('G1234567-B');

    $longest = str_repeat('9', 32);
    saveStudent($a, ['cid' => implode(' ', str_split($longest, 4))], $student);
    expect(inSchool($a, fn (): ?string => Student::query()->find($student->id)?->cid))->toBe($longest);

    // One more is refused, and the refusal carries none of it.
    $tooLong = 'X7'.str_repeat('5', 31);
    $error = studentFieldError($a, ['cid' => $tooLong], $student);
    expect($error?->field)->toBe('cid')
        ->and($error?->messageKey)->toBe('people.student.cid_invalid')
        ->and(str_contains((string) $error?->getMessage().__($error->messageKey ?? ''), 'X7'))->toBeFalse()
        ->and(str_contains((string) $error?->getTraceAsString(), 'X7'))->toBeFalse()
        ->and(inSchool($a, fn (): ?string => Student::query()->find($student->id)?->cid))->toBe($longest);

    // Blank clears both columns.
    saveStudent($a, ['cid' => '   '], $student);
    expect(inSchool($a, fn (): array => dbRow('select cid_encrypted, cid_hash from students where id = ?', [$student->id])))
        ->toBe(['cid_encrypted' => null, 'cid_hash' => null]);
});

it('refuses a name or an admission number longer than 255 characters', function (string $field): void {
    [$a] = twoSchools();

    expect(studentFieldError($a, pema([$field => str_repeat('a', 256)]))?->field)->toBe($field)
        ->and(saveStudent($a, pema([$field => str_repeat('a', 255)]))->exists)->toBeTrue();
})->with(['first_name', 'last_name', 'admission_no']);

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

it('refuses to boot in production without the CID key, rather than at the first CID saved', function (): void {
    $boot = fn () => (new PeopleServiceProvider(app()))->boot();

    config(['identity.cid_hmac_key' => '']);
    $boot(); // Anywhere else a missing key is found when a CID is hashed.

    app()->detectEnvironment(fn (): string => 'production');

    try {
        expect($boot)->toThrow(RuntimeException::class, 'CID_HMAC_KEY');

        config(['identity.cid_hmac_key' => 'base64:'.base64_encode(random_bytes(32))]);
        $boot();
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }

    expect(app()->isProduction())->toBeFalse();
});

it('keeps the CID out of an exception\'s trace arguments, whatever php.ini says', function (): void {
    expect(ini_get('zend.exception_ignore_args'))->toBe('1');

    config(['identity.cid_hmac_key' => '']);
    $thrown = null;

    try {
        // A direct model write: fill() and setAttribute() hold the plaintext as ordinary arguments.
        (new Student)->fill(['cid' => '11501001234']);
    } catch (RuntimeException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()
        ->and(str_contains((string) $thrown?->getTraceAsString(), '11501001234'))->toBeFalse()
        ->and(str_contains(serialize(array_column($thrown?->getTrace() ?? [], 'args')), '11501001234'))->toBeFalse();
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

/**
 * A student of the current school enrolled in V-A of the current 2026 year from 1 March, with V-B beside it.
 *
 * @return array{student: Student, enrolment: Enrolment, a: Section, b: Section}
 */
function enrolledStudent(): array
{
    $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
    $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);
    $a = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $five->id, 'name' => 'A']);
    $b = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $five->id, 'name' => 'B']);
    $student = app(SaveStudent::class)->handle(pema());

    return ['student' => $student, 'enrolment' => app(EnrolStudent::class)->handle($student, $a, CarbonImmutable::parse('2026-03-01')), 'a' => $a, 'b' => $b];
}

/** @return list<array{0: string, 1: string, 2: string|null}> section, starts_on, ends_on */
function studentPlacements(Enrolment $enrolment): array
{
    return array_values(EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->orderBy('starts_on')->get()
        ->map(fn (EnrolmentPlacement $p): array => [$p->section_id, $p->starts_on->toDateString(), $p->ends_on?->toDateString()])
        ->all());
}

it('closes the current enrolment and its open placement when a student leaves', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolledStudent();
        app(ChangeSection::class)->handle($s['enrolment'], $s['b'], CarbonImmutable::parse('2026-06-15'));

        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-08-20'], $s['student']);

        $enrolment = Enrolment::query()->findOrFail($s['enrolment']->id);
        expect(Student::query()->findOrFail($s['student']->id)->status)->toBe(StudentStatus::Left)
            ->and($enrolment->status)->toBe(EnrolmentStatus::Left)
            ->and($enrolment->left_on?->toDateString())->toBe('2026-08-20')
            ->and(studentPlacements($enrolment))->toBe([[$s['a']->id, '2026-03-01', '2026-06-14'], [$s['b']->id, '2026-06-15', '2026-08-20']]);

        // Saving the left student again (a corrected name, the same status) closes nothing a second time.
        app(SaveStudent::class)->handle(['first_name' => 'Pema T.', 'status' => 'left', 'left_on' => '2026-09-30'], $s['student']);
        expect(Enrolment::query()->findOrFail($s['enrolment']->id)->left_on?->toDateString())->toBe('2026-08-20')
            ->and(studentPlacements($enrolment)[1][2])->toBe('2026-08-20');
    });
});

it('uses the school\'s today as the leaving date when none is given', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolledStudent();

        // 19:30 UTC on the 9th is already the 10th in Thimphu.
        Carbon::setTestNow('2026-07-09 19:30:00');
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => ''], $s['student']);

        expect(Enrolment::query()->findOrFail($s['enrolment']->id)->left_on?->toDateString())->toBe('2026-07-10')
            ->and(studentPlacements($s['enrolment']))->toBe([[$s['a']->id, '2026-03-01', '2026-07-10']]);
    });
});

it('refuses a leaving date that is not a date, or is before the student joined their class or current section', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolledStudent();
        app(ChangeSection::class)->handle($s['enrolment'], $s['b'], CarbonImmutable::parse('2026-06-15'));

        foreach (['31-08-2026' => 'people.student.left_on_invalid', '2026-02-28' => 'people.student.left_on_too_early', '2026-06-14' => 'people.student.left_on_too_early'] as $leftOn => $message) {
            $error = null;
            try {
                app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => $leftOn], $s['student']);
            } catch (FieldError $e) {
                $error = $e;
            }
            expect($error?->field)->toBe('left_on')
                ->and($error?->messageKey)->toBe($message)
                ->and(__($message))->not->toBe($message);
        }

        // Nothing was written: still an active student in an active enrolment with an open placement.
        expect(Student::query()->findOrFail($s['student']->id)->status)->toBe(StudentStatus::Active)
            ->and(Enrolment::query()->findOrFail($s['enrolment']->id)->status)->toBe(EnrolmentStatus::Active)
            ->and(studentPlacements($s['enrolment'])[1])->toBe([$s['b']->id, '2026-06-15', null]);

        // The first day in the current section is a valid last day.
        // The caller's copy was not marked as left by the refused saves either.
        expect($s['student']->status)->not->toBe(StudentStatus::Left);
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-06-15'], $s['student']);
        expect(studentPlacements($s['enrolment'])[1])->toBe([$s['b']->id, '2026-06-15', '2026-06-15']);
    });
});

it('lets a student with no current enrolment leave, and ignores a leaving date on any other save', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $unenrolled = app(SaveStudent::class)->handle(pema(['admission_no' => 'A-900']));
        app(SaveStudent::class)->handle(['status' => 'left'], $unenrolled);
        expect(Student::query()->findOrFail($unenrolled->id)->status)->toBe(StudentStatus::Left);

        $s = enrolledStudent();
        app(SaveStudent::class)->handle(['last_name' => 'Dorji W.', 'left_on' => '2026-05-01'], $s['student']);
        expect(Enrolment::query()->findOrFail($s['enrolment']->id)->status)->toBe(EnrolmentStatus::Active)
            ->and(studentPlacements($s['enrolment']))->toBe([[$s['a']->id, '2026-03-01', null]]);
    });
});

/**
 * enrolledStudent(), also enrolled ahead in VI-A of the upcoming 2027 year (from 1 March 2027).
 *
 * @return array{student: Student, enrolment: Enrolment, a: Section, b: Section, upcoming: Enrolment, y27: AcademicYear}
 */
function studentEnrolledAhead(): array
{
    $s = enrolledStudent();
    $y27 = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
    $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
    $via = Section::factory()->create(['academic_year_id' => $y27->id, 'class_id' => $six->id, 'name' => 'A']);

    return [...$s, 'upcoming' => app(EnrolStudent::class)->handle($s['student'], $via, CarbonImmutable::parse('2027-03-01')), 'y27' => $y27];
}

it('refuses a leaver who is enrolled in the coming year until the caller says what to do with that enrolment', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = studentEnrolledAhead();

        expect(refusedWith(fn () => app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-08-20'], $s['student'])))->toBe('upcoming_enrolment|people.student.upcoming_enrolment_required')
            ->and(refusedWith(fn () => app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-08-20', 'upcoming_enrolment' => 'keep'], $s['student'])))->toBe('upcoming_enrolment|people.student.upcoming_enrolment_invalid');

        // Nothing was written.
        expect(Student::query()->findOrFail($s['student']->id)->status)->toBe(StudentStatus::Active)
            ->and(Enrolment::query()->findOrFail($s['enrolment']->id)->status)->toBe(EnrolmentStatus::Active)
            ->and(Enrolment::query()->findOrFail($s['upcoming']->id)->status)->toBe(EnrolmentStatus::Active);
    });
});

it('closes a leaver\'s coming-year enrolment from the later of the leaving date and that year\'s start', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = studentEnrolledAhead();

        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-08-20', 'upcoming_enrolment' => 'close'], $s['student']);

        $upcoming = Enrolment::query()->findOrFail($s['upcoming']->id);
        expect(Enrolment::query()->findOrFail($s['enrolment']->id)->left_on?->toDateString())->toBe('2026-08-20')
            ->and($upcoming->status)->toBe(EnrolmentStatus::Left)
            ->and($upcoming->left_on?->toDateString())->toBe('2027-03-01')
            ->and(studentPlacements($upcoming)[0][1])->toBe('2027-03-01')
            ->and(studentPlacements($upcoming)[0][2])->toBe('2027-03-01');
    });
});

it('closes a coming-year enrolment on the leaving date when that is after the year starts', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = studentEnrolledAhead();

        // O15: leaving dates are not limited to the current year.
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2027-04-10', 'upcoming_enrolment' => 'close'], $s['student']);

        $upcoming = Enrolment::query()->findOrFail($s['upcoming']->id);
        expect($upcoming->left_on?->toDateString())->toBe('2027-04-10')
            ->and(studentPlacements($upcoming)[0][2])->toBe('2027-04-10');
    });
});

it('voids a leaver\'s coming-year enrolment when asked to', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = studentEnrolledAhead();
        Carbon::setTestNow('2026-08-20 03:00:00');

        app(SaveStudent::class)->handle(['status' => 'left', 'upcoming_enrolment' => 'void'], $s['student']);

        $upcoming = Enrolment::query()->findOrFail($s['upcoming']->id);
        expect(Student::query()->findOrFail($s['student']->id)->status)->toBe(StudentStatus::Left)
            ->and(Enrolment::query()->findOrFail($s['enrolment']->id)->status)->toBe(EnrolmentStatus::Left)
            ->and($upcoming->status)->toBe(EnrolmentStatus::Void)
            // Never before the placement started.
            ->and(studentPlacements($upcoming)[0][2])->toBe('2027-03-01');
    });
});

it('ignores upcoming_enrolment when the leaver has no coming-year enrolment', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolledStudent();

        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-08-20', 'upcoming_enrolment' => 'anything'], $s['student']);

        expect(Student::query()->findOrFail($s['student']->id)->status)->toBe(StudentStatus::Left);
    });
});

/**
 * enrolledStudent(), who left on 30 June 2026 (enrolment and placement closed then).
 *
 * @return array{student: Student, enrolment: Enrolment, a: Section, b: Section}
 */
function studentWhoLeft(): array
{
    $s = enrolledStudent();
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-06-30'], $s['student']);

    return $s;
}

it('re-admits a student into the same year: the enrolment is active again and a new placement starts after the gap', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = studentWhoLeft();

        app(ReadmitStudent::class)->handle($s['student'], $s['b'], CarbonImmutable::parse('2026-08-01'));

        $enrolment = Enrolment::query()->findOrFail($s['enrolment']->id);
        expect(Student::query()->findOrFail($s['student']->id)->status)->toBe(StudentStatus::Active)
            ->and($s['student']->status)->toBe(StudentStatus::Active)
            ->and($enrolment->status)->toBe(EnrolmentStatus::Active)
            ->and($enrolment->left_on)->toBeNull()
            ->and(Enrolment::query()->where('student_id', $s['student']->id)->count())->toBe(1)
            ->and(studentPlacements($enrolment))->toBe([[$s['a']->id, '2026-03-01', '2026-06-30'], [$s['b']->id, '2026-08-01', null]])
            ->and($s['student']->currentEnrolment()->first()?->id)->toBe($enrolment->id);
    });
});

it('re-admits on the school\'s today by default', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = studentWhoLeft();
        Carbon::setTestNow('2026-09-01 19:30:00');

        app(ReadmitStudent::class)->handle($s['student'], $s['a']);

        expect(studentPlacements($s['enrolment'])[1])->toBe([$s['a']->id, '2026-09-02', null]);
    });
});

it('re-admits a student whose enrolment for the year was voided with a fresh enrolment', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = studentWhoLeft();
        app(VoidEnrolment::class)->handle($s['enrolment']);

        app(ReadmitStudent::class)->handle($s['student'], $s['b'], CarbonImmutable::parse('2026-08-01'));

        $fresh = $s['student']->currentEnrolment()->first();
        expect($fresh?->id)->not->toBe($s['enrolment']->id)
            ->and($fresh?->status)->toBe(EnrolmentStatus::Active)
            ->and($fresh?->joined_on->toDateString())->toBe('2026-08-01')
            ->and($fresh === null ? [] : studentPlacements($fresh))->toBe([[$s['b']->id, '2026-08-01', null]])
            ->and(Enrolment::query()->findOrFail($s['enrolment']->id)->status)->toBe(EnrolmentStatus::Void)
            ->and(Student::query()->findOrFail($s['student']->id)->status)->toBe(StudentStatus::Active);
    });
});

it('refuses to re-admit a student who has not left', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = enrolledStudent();

        // Decided on the student as stored, not on the caller's copy.
        $stale = Student::query()->findOrFail($s['student']->id)->forceFill(['status' => 'left']);

        expect(refusedWith(fn () => app(ReadmitStudent::class)->handle($stale, $s['b'], CarbonImmutable::parse('2026-08-01'))))->toBe('student_id|people.readmission.not_left')
            ->and(studentPlacements($s['enrolment']))->toBe([[$s['a']->id, '2026-03-01', null]]);
    });
});

it('refuses a re-admission date on or before the day the last placement ended', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = studentWhoLeft();

        foreach (['2026-06-30', '2026-05-01'] as $on) {
            expect(refusedWith(fn () => app(ReadmitStudent::class)->handle($s['student'], $s['b'], CarbonImmutable::parse($on))))->toBe('on|people.readmission.too_early');
        }

        expect(Student::query()->findOrFail($s['student']->id)->status)->toBe(StudentStatus::Left)
            ->and(Enrolment::query()->findOrFail($s['enrolment']->id)->status)->toBe(EnrolmentStatus::Left)
            ->and(studentPlacements($s['enrolment']))->toHaveCount(1);
    });
});

it('refuses a re-admission into another class of the same year, a voided section, a year that is not current, or a date outside the year', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = studentWhoLeft();
        $year = AcademicYear::query()->findOrFail($s['a']->academic_year_id);
        $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
        $via = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $six->id, 'name' => 'A']);
        $c = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $s['a']->class_id, 'name' => 'C']);
        app(VoidSection::class)->handle($c);
        $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
        $nextA = Section::factory()->create(['academic_year_id' => $next->id, 'class_id' => $s['a']->class_id, 'name' => 'A']);
        $readmit = fn (Section $to, string $on = '2026-08-01'): ?string => refusedWith(fn () => app(ReadmitStudent::class)->handle($s['student'], $to, CarbonImmutable::parse($on)));

        expect($readmit($via))->toBe('section_id|people.readmission.other_class')
            ->and($readmit($c))->toBe('section_id|people.enrolment.section_void')
            ->and($readmit($nextA, '2027-03-01'))->toBe('section_id|people.readmission.not_current_year')
            ->and($readmit($s['b'], '2026-12-16'))->toBe('on|people.readmission.outside_year')
            ->and(Student::query()->findOrFail($s['student']->id)->status)->toBe(StudentStatus::Left);
    });
});

it('restores the student login on re-admission when login_enabled', function (): void {
    [$a] = twoSchools();

    $s = inSchool($a, function (): array {
        $s = enrolledStudent();
        app(SaveStudent::class)->handle(['email' => 'pema@example.com', 'login_enabled' => true], $s['student']);

        return $s;
    });
    $user = app(IdentityBinder::class)->onVerified(identifierOf('pema@example.com'));
    expect(hasStudentRole($a, $user))->toBeTrue();

    inSchool($a, fn () => app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-06-30'], $s['student']));
    expect(bindingsIn($a))->toBe([])
        ->and(hasStudentRole($a, $user))->toBeFalse();

    inSchool($a, fn () => app(ReadmitStudent::class)->handle($s['student'], $s['a'], CarbonImmutable::parse('2026-08-01')));

    expect(bindingsIn($a))->toBe([['user_id' => $user->id, 'kind' => 'student', 'subject_id' => $s['student']->id, 'matched_on' => 'email']])
        ->and(hasStudentRole($a, $user))->toBeTrue();
});

it('re-admits a leaver whose coming-year enrolment the leave closed, voiding that enrolment so they can be enrolled there again', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = studentEnrolledAhead();
        $nextSection = Section::query()->findOrFail(EnrolmentPlacement::query()->where('enrolment_id', $s['upcoming']->id)->firstOrFail()->section_id);
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-08-20', 'upcoming_enrolment' => 'close'], $s['student']);
        expect(Enrolment::query()->findOrFail($s['upcoming']->id)->left_on?->toDateString())->toBe('2027-03-01');

        // The closed coming-year placement (ended 2027-03-01) does not make an in-year return date "too early".
        app(ReadmitStudent::class)->handle($s['student'], $s['b'], CarbonImmutable::parse('2026-09-01'));

        expect(Student::query()->findOrFail($s['student']->id)->status)->toBe(StudentStatus::Active)
            ->and(studentPlacements($s['enrolment']))->toBe([[$s['a']->id, '2026-03-01', '2026-08-20'], [$s['b']->id, '2026-09-01', null]])
            ->and(Enrolment::query()->findOrFail($s['upcoming']->id)->status)->toBe(EnrolmentStatus::Void)
            // Closed by the leave (archived), then voided by the re-admission (an audited update).
            ->and(dbStrings("select after->>'status' from audit_events where subject_id = ? and action = 'people.enrolment.updated'", [$s['upcoming']->id]))->toBe(['void']);

        // The coming year is open to the student again.
        $again = app(EnrolStudent::class)->handle($s['student'], $nextSection, CarbonImmutable::parse('2027-03-01'));
        expect($again->status)->toBe(EnrolmentStatus::Active)
            ->and($again->id)->not->toBe($s['upcoming']->id);
    });
});

it('leaves a coming-year enrolment alone on re-admission unless the leave closed it before it started', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $s = studentEnrolledAhead();
        // Closed after the coming year started: a real leaving from that year, kept as it is.
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-08-20', 'upcoming_enrolment' => 'close'], $s['student']);
        $upcoming = Enrolment::query()->findOrFail($s['upcoming']->id);
        $upcoming->fill(['left_on' => '2027-04-01'])->save();

        app(ReadmitStudent::class)->handle($s['student'], $s['b'], CarbonImmutable::parse('2026-09-01'));

        expect(Enrolment::query()->findOrFail($s['upcoming']->id)->status)->toBe(EnrolmentStatus::Left);
    });
});

it('refuses a return date before the reopened enrolment\'s own earlier placements, even when it is inside the year', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        // The year starts in January; the student joined in March and left in August.
        $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-15']);
        $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);
        $a = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $five->id, 'name' => 'A']);
        $student = app(SaveStudent::class)->handle(pema());
        $enrolment = app(EnrolStudent::class)->handle($student, $a, CarbonImmutable::parse('2026-03-01'));
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-08-20'], $student);

        expect(refusedWith(fn () => app(ReadmitStudent::class)->handle($student, $a, CarbonImmutable::parse('2026-02-01'))))->toBe('on|people.readmission.too_early')
            ->and(Student::query()->findOrFail($student->id)->status)->toBe(StudentStatus::Left)
            ->and(studentPlacements($enrolment))->toBe([[$a->id, '2026-03-01', '2026-08-20']]);
    });
});

it('refuses a return date before the earlier placements of an enrolment whose class was corrected and section changed', function (): void {
    [$school] = twoSchools();

    inSchool($school, function (): void {
        $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-15']);
        $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);
        $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
        $va = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $five->id, 'name' => 'A']);
        $via = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $six->id, 'name' => 'A']);
        $vib = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $six->id, 'name' => 'B']);
        $student = app(SaveStudent::class)->handle(pema());
        $enrolment = app(EnrolStudent::class)->handle($student, $va, CarbonImmutable::parse('2026-03-01'));
        app(ChangeClass::class)->handle($enrolment, $via);
        app(ChangeSection::class)->handle($enrolment, $vib, CarbonImmutable::parse('2026-05-01'));
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-08-20'], $student);

        foreach (['2026-02-01', '2026-04-01', '2026-08-20'] as $on) {
            expect(refusedWith(fn () => app(ReadmitStudent::class)->handle($student, $via, CarbonImmutable::parse($on))))->toBe('on|people.readmission.too_early');
        }

        expect(studentPlacements($enrolment))->toBe([[$via->id, '2026-03-01', '2026-04-30'], [$vib->id, '2026-05-01', '2026-08-20']]);
    });
});
