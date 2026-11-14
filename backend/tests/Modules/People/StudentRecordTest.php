<?php

declare(strict_types=1);

use App\Modules\People\Actions\LinkGuardian;
use App\Modules\People\Actions\SaveEmergencyContacts;
use App\Modules\People\Actions\SaveGuardian;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Dzongkhag;
use App\Modules\People\GuardianContactMismatch;
use App\Modules\People\GuardianRole;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\People\Models\StudentEmergencyContact;
use App\Modules\People\Support\CidHasher;
use App\Platform\Http\FieldError;
use App\Platform\Identity\ContactDirectory;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function admissionForm(array $extra = []): array
{
    return [
        'first_name' => 'Karma', 'last_name' => 'Yangzom', 'admission_no' => 'A-101',
        'nationality' => ' Bhutanese ', 'emis_code' => 'EMIS-1001', 'religion' => 'Buddhist', 'home_language' => 'Dzongkha',
        'previous_school' => 'Little Steps ECCD', 'previous_grade' => 'ECCD',
        'application_date' => '2026-11-02', 'application_no' => 'APP-2027-001', 'office_remarks' => 'Sibling in class III.',
        'present_village' => 'Babesa', 'present_gewog' => 'Chang', 'present_dzongkhag' => 'thimphu',
        'permanent_village' => 'Ura', 'permanent_gewog' => 'Ura', 'permanent_dzongkhag' => Dzongkhag::Bumthang,
        ...$extra,
    ];
}

/**
 * @param  array<string, mixed>  $data
 */
function recordFieldError(School $school, array $data, ?Student $student = null): ?FieldError
{
    try {
        inSchool($school, fn (): Student => app(SaveStudent::class)->handle($data, $student));
    } catch (FieldError $e) {
        return $e;
    }

    return null;
}

/**
 * The action, before and after of every audit row about $subjectId, as text.
 *
 * @return list<string>
 */
function recordAuditText(School $school, string $subjectId): array
{
    return inSchool($school, fn (): array => dbStrings("select action || ' ' || coalesce(\"before\"::text, '') || coalesce(\"after\"::text, '') from audit_events where subject_id = ? order by occurred_at, id", [$subjectId]));
}

/**
 * @param  array<string, mixed>  $data
 */
function cidGuardianSave(School $school, array $data, ?Guardian $guardian = null): Guardian
{
    return inSchool($school, fn (): Guardian => app(SaveGuardian::class)->handle($data, $guardian));
}

/**
 * @param  array<string, mixed>  $data
 */
function cidGuardianError(School $school, array $data, ?Guardian $guardian = null): ?FieldError
{
    try {
        cidGuardianSave($school, $data, $guardian);
    } catch (FieldError $e) {
        return $e;
    }

    return null;
}

it('stores the admission-form fields and refuses a duplicate EMIS code or application no in the same school', function (): void {
    [$a] = twoSchools();

    $student = inSchool($a, fn (): Student => app(SaveStudent::class)->handle(admissionForm()));
    $stored = inSchool($a, fn (): ?Student => Student::query()->find($student->id));

    expect($stored?->nationality)->toBe('Bhutanese')
        ->and($stored?->emis_code)->toBe('EMIS-1001')
        ->and($stored?->religion)->toBe('Buddhist')
        ->and($stored?->home_language)->toBe('Dzongkha')
        ->and($stored?->previous_school)->toBe('Little Steps ECCD')
        ->and($stored?->previous_grade)->toBe('ECCD')
        ->and($stored?->application_date?->toDateString())->toBe('2026-11-02')
        ->and($stored?->application_no)->toBe('APP-2027-001')
        ->and($stored?->office_remarks)->toBe('Sibling in class III.')
        ->and($stored?->present_village)->toBe('Babesa')
        ->and($stored?->present_gewog)->toBe('Chang')
        ->and($stored?->present_dzongkhag)->toBe(Dzongkhag::Thimphu)
        ->and($stored?->permanent_village)->toBe('Ura')
        ->and($stored?->permanent_dzongkhag)->toBe(Dzongkhag::Bumthang)
        ->and($stored?->hasAllergyNote())->toBeFalse();

    // Twenty dzongkhags, each with a label.
    expect(Dzongkhag::cases())->toHaveCount(20)
        ->and(Dzongkhag::SamdrupJongkhar->label())->toBe('Samdrup Jongkhar');

    // Blank clears; an absent key keeps.
    inSchool($a, fn (): Student => app(SaveStudent::class)->handle(['religion' => '  ', 'present_dzongkhag' => ''], $student));
    $stored = inSchool($a, fn (): ?Student => Student::query()->find($student->id));
    expect($stored?->religion)->toBeNull()
        ->and($stored?->present_dzongkhag)->toBeNull()
        ->and($stored?->emis_code)->toBe('EMIS-1001');

    // Another student of the school may not reuse either number; the refusal names the field.
    expect(recordFieldError($a, admissionForm(['admission_no' => 'A-102', 'application_no' => null]))?->messageKey)->toBe('people.student.emis_code_taken')
        ->and(recordFieldError($a, admissionForm(['admission_no' => 'A-102', 'emis_code' => null]))?->messageKey)->toBe('people.student.application_no_taken')
        ->and(recordFieldError($a, admissionForm(['admission_no' => 'A-102', 'emis_code' => null, 'application_no' => null, 'present_dzongkhag' => 'atlantis']))?->field)->toBe('present_dzongkhag')
        ->and(recordFieldError($a, admissionForm(['admission_no' => 'A-102', 'emis_code' => null, 'application_no' => null, 'application_date' => '2026-02-30']))?->messageKey)->toBe('people.student.application_date_invalid')
        ->and(recordFieldError($a, admissionForm(['admission_no' => 'A-102', 'emis_code' => null, 'application_no' => null, 'office_remarks' => str_repeat('a', 2001)]))?->messageKey)->toBe('people.student.office_remarks_invalid');

    // The database refuses them too, and the indexes are mapped back to their fields for a racing save.
    inSchool($a, function (): void {
        expectViolation(fn () => Student::factory()->create(['emis_code' => 'EMIS-1001']), 'students_school_id_emis_code_unique');
        expectViolation(fn () => Student::factory()->create(['application_no' => 'APP-2027-001']), 'students_school_id_application_no_unique');
        // Students without either number do not collide.
        Student::factory()->count(2)->create();
    });
    expect(SaveStudent::fieldErrorFor('students_school_id_emis_code_unique')?->field)->toBe('emis_code')
        ->and(SaveStudent::fieldErrorFor('students_school_id_application_no_unique')?->field)->toBe('application_no');

    // A dzongkhag outside the 20 is refused at the database.
    inSchool($a, fn () => expectViolation(fn () => DB::table('students')->where('id', $student->id)->update(['permanent_dzongkhag' => 'atlantis']), 'students_permanent_dzongkhag_check'));
});

it('allows the same EMIS code in two different schools', function (): void {
    [$a, $b] = twoSchools();

    $first = inSchool($a, fn (): Student => app(SaveStudent::class)->handle(admissionForm()));
    $second = inSchool($b, fn (): Student => app(SaveStudent::class)->handle(admissionForm()));

    expect($first->emis_code)->toBe('EMIS-1001')
        ->and($second->emis_code)->toBe('EMIS-1001')
        ->and($second->application_no)->toBe('APP-2027-001');
});

it('stores a passport number encrypted and never in the audit log', function (): void {
    [$a] = twoSchools();

    $student = inSchool($a, fn (): Student => app(SaveStudent::class)->handle(admissionForm(['passport_no' => ' P 1234567 '])));

    $raw = inSchool($a, fn (): array => dbRow('select passport_no from students where id = ?', [$student->id]));
    expect($raw['passport_no'])->toBeString()
        ->and(str_contains(is_string($raw['passport_no']) ? $raw['passport_no'] : '', '1234567'))->toBeFalse()
        ->and(inSchool($a, fn (): ?string => Student::query()->find($student->id)?->passport_no))->toBe('P 1234567')
        ->and(array_keys($student->toArray()))->not->toContain('passport_no');

    // The same number again changes nothing (no re-encryption, no audit row); a new one is redacted.
    inSchool($a, fn (): Student => app(SaveStudent::class)->handle(['passport_no' => 'P 1234567'], $student));
    inSchool($a, fn (): Student => app(SaveStudent::class)->handle(['passport_no' => 'P 7654321'], $student));

    $audit = recordAuditText($a, $student->id);
    expect($audit)->toHaveCount(2);
    foreach ($audit as $row) {
        expect($row)->not->toContain('1234567')
            ->and($row)->not->toContain('7654321')
            ->and($row)->toContain('"passport_no": "[redacted]"');
    }

    expect(recordFieldError($a, ['passport_no' => str_repeat('P', 33)], $student)?->messageKey)->toBe('people.student.passport_no_invalid');
});

it('keeps up to three guardians in fixed roles and refuses a second Father', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $student = Student::factory()->create();
        $link = app(LinkGuardian::class);

        $fatherGuardian = Guardian::factory()->create();
        $father = $link->handle($fatherGuardian, $student, true, GuardianRole::Father);
        $link->handle(Guardian::factory()->create(), $student, null, GuardianRole::Mother);
        $guardian = $link->handle(Guardian::factory()->create(), $student, null, GuardianRole::Guardian, '  Maternal uncle ');

        expect($father->role)->toBe(GuardianRole::Father)
            ->and($father->is_primary)->toBeTrue()
            ->and($guardian->relationship)->toBe('Maternal uncle')
            ->and(dbStrings('select role from guardian_students where student_id = ? order by role', [$student->id]))
            ->toBe(['father', 'guardian', 'mother']);

        // A second Father is refused, naming the field; nothing is written.
        $second = Guardian::factory()->create();
        $refused = null;
        try {
            $link->handle($second, $student, null, GuardianRole::Father);
        } catch (FieldError $e) {
            $refused = $e;
        }
        expect($refused?->field)->toBe('role')
            ->and($refused?->messageKey)->toBe('people.guardian.role_taken')
            ->and(GuardianStudent::query()->where('guardian_id', $second->id)->exists())->toBeFalse();

        // Linking the Father again in his own slot changes nothing; the database refuses a second Father too.
        expect($link->handle($fatherGuardian, $student, null, GuardianRole::Father)->id)->toBe($father->id);
        expectViolation(fn () => GuardianStudent::factory()->create(['student_id' => $student->id, 'role' => GuardianRole::Father]), 'guardian_students_school_id_student_id_role_unique');
        expect(LinkGuardian::ROLE_INDEX)->toBe('guardian_students_school_id_student_id_role_unique');

        // Links made before the slots existed have no role, and any number of them may coexist.
        GuardianStudent::factory()->count(2)->create(['student_id' => $student->id]);
        expect(GuardianStudent::query()->where('student_id', $student->id)->whereNull('role')->count())->toBe(2);

        // Another student's Father slot is free.
        expect($link->handle($second, Student::factory()->create(), null, GuardianRole::Father)->role)->toBe(GuardianRole::Father);
    });
});

it('reuses a guardian by CID for a sibling, and raises a mismatch when CID and phone point at different guardians', function (): void {
    [$a, $b] = twoSchools();

    $father = cidGuardianSave($a, ['name' => 'Sonam Tobgay', 'phone' => '17112233', 'cid' => '1150 1001 234', 'occupation' => 'Engineer', 'work_address' => 'Thimphu']);
    // The sibling's form gives the same CID, spaced differently, and no phone: the same record, filled in.
    $again = cidGuardianSave($a, ['name' => 'Sonam T.', 'cid' => '11501001234', 'email' => 'sonam@example.com']);

    expect($again->id)->toBe($father->id)
        ->and($again->wasRecentlyCreated)->toBeFalse()
        ->and(inSchool($a, fn (): int => Guardian::query()->count()))->toBe(1);

    $stored = inSchool($a, fn (): ?Guardian => Guardian::query()->find($father->id));
    expect($stored?->name)->toBe('Sonam Tobgay')
        ->and($stored?->email)->toBe('sonam@example.com')
        ->and($stored?->occupation)->toBe('Engineer')
        ->and($stored?->work_address)->toBe('Thimphu')
        ->and($stored?->cid)->toBe('11501001234')
        ->and($stored?->cid_hash)->toBe(CidHasher::hash('11501001234'))
        ->and(array_keys($stored?->toArray() ?? []))->not->toContain('cid_encrypted', 'cid_hash', 'cid');

    // A CID that belongs to another guardian than the phone does.
    $mother = cidGuardianSave($a, ['name' => 'Pema Choden', 'phone' => '77445566']);
    $mismatch = cidGuardianError($a, ['name' => 'Pema', 'phone' => '77445566', 'cid' => '11501001234']);
    expect($mismatch)->toBeInstanceOf(GuardianContactMismatch::class)
        ->and($mismatch?->field)->toBe('cid')
        ->and($mismatch?->messageKey)->toBe('people.guardian.cid_mismatch')
        ->and($mismatch?->getMessage())->not->toContain('11501001234');

    // The phone's guardian already has another CID; and an update onto another guardian's CID.
    expect(cidGuardianError($a, ['name' => 'Sonam', 'phone' => '17112233', 'cid' => '99999999999'])?->field)->toBe('cid')
        ->and(cidGuardianError($a, ['cid' => '11501001234'], $mother)?->field)->toBe('cid')
        ->and(cidGuardianError($a, ['name' => 'New', 'cid' => str_repeat('1', 33)])?->messageKey)->toBe('people.guardian.cid_invalid')
        ->and(SaveGuardian::CID_INDEX)->toBe('guardians_school_id_cid_hash_unique');

    // At the database, and only within the school.
    inSchool($a, fn () => expectViolation(fn () => Guardian::factory()->create(['cid' => '11501001234']), 'guardians_school_id_cid_hash_unique'));
    expect(inSchool($b, fn (): Guardian => app(SaveGuardian::class)->handle(['name' => 'Other school', 'cid' => '11501001234']))->wasRecentlyCreated)->toBeTrue();

    // Never in the audit log.
    foreach (recordAuditText($a, $father->id) as $row) {
        expect($row)->not->toContain('11501001234')
            ->and($row)->not->toContain('1150 1001 234');
    }
    expect(implode("\n", recordAuditText($a, $father->id)))->toContain('"cid_encrypted": "[redacted]"');
});

it('never offers an emergency contact phone to sign-in', function (): void {
    [$a] = twoSchools();

    $student = inSchool($a, fn (): Student => Student::factory()->create());
    $save = fn (array $contacts): array => inSchool($a, fn (): array => app(SaveEmergencyContacts::class)->handle($student, $contacts));

    $first = $save([
        ['name' => 'Tshering Lhamo', 'relationship' => 'Aunt', 'phone' => '17 99 88 77'],
        ['name' => 'Ugyen', 'phone' => '+97577112200'],
    ]);
    expect(array_map(fn (StudentEmergencyContact $c): array => [$c->name, $c->relationship, $c->phone], $first))->toBe([
        ['Tshering Lhamo', 'Aunt', '+97517998877'],
        ['Ugyen', null, '+97577112200'],
    ]);

    // Not a contact any identity lookup knows: a code is never sent for it, and proving it binds nothing.
    $identifier = identifierOf('+97517998877');
    expect(app(ContactDirectory::class)->isKnown($identifier))->toBeFalse()
        ->and(app(ContactDirectory::class)->matches($identifier))->toBe([]);
    $user = app(IdentityBinder::class)->onVerified($identifier);
    expect(array_filter(bindingsIn($a), fn (array $b): bool => $b['user_id'] === $user->id))->toBe([]);

    // Saving replaces the set: a contact still given keeps its row; one left out is deleted and audited.
    $second = $save([['name' => 'Ugyen', 'phone' => '77112200'], ['name' => 'Dorji', 'relationship' => 'Grandfather', 'phone' => '16123456']]);
    expect($second[0]->id)->toBe($first[1]->id)
        ->and(array_map(fn (StudentEmergencyContact $c): string => $c->name, $second))->toBe(['Ugyen', 'Dorji'])
        ->and(recordAuditText($a, $first[0]->id))->toHaveCount(2)
        ->and(recordAuditText($a, $first[0]->id)[1])->toStartWith('people.student_emergency_contact.deleted');

    // At most three, each with a name and a valid phone; a refusal writes nothing.
    $four = array_fill(0, 4, ['name' => 'X', 'phone' => '17000001']);
    $refusal = function (array $contacts) use ($save): ?FieldError {
        try {
            $save($contacts);
        } catch (FieldError $e) {
            return $e;
        }

        return null;
    };
    expect($refusal($four)?->messageKey)->toBe('people.emergency_contact.too_many')
        ->and($refusal([['name' => '', 'phone' => '17000001']])?->field)->toBe('emergency_contacts.0.name')
        ->and($refusal([['name' => 'Ugyen', 'phone' => '77112200'], ['name' => 'Y', 'phone' => '12345']])?->field)->toBe('emergency_contacts.1.phone')
        ->and($refusal([['name' => 'Y']])?->messageKey)->toBe('people.emergency_contact.phone_required')
        ->and(inSchool($a, fn (): int => StudentEmergencyContact::query()->where('student_id', $student->id)->count()))->toBe(2);

    // The database refuses a phone that is not normalised.
    inSchool($a, fn () => expectViolation(fn () => StudentEmergencyContact::factory()->create(['student_id' => $student->id, 'phone' => '17998877']), 'student_emergency_contacts_phone_e164'));

    // An empty list clears them.
    expect($save([]))->toBe([]);
});

it('writes a guardian\'s relationship to the student whenever it is given, with or without a slot', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $student = Student::factory()->create();
        $guardian = Guardian::factory()->create();
        $link = app(LinkGuardian::class);

        expect($link->handle($guardian, $student, null, null, ' Grandmother ')->relationship)->toBe('Grandmother')
            ->and($link->handle($guardian, $student, null, GuardianRole::Guardian)->relationship)->toBe('Grandmother')
            ->and(GuardianStudent::query()->where('student_id', $student->id)->value('relationship'))->toBe('Grandmother');
    });
});

it('locks the student before reading its emergency contacts', function (): void {
    [$a] = twoSchools();
    $student = inSchool($a, fn (): Student => Student::factory()->create());

    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (str_contains($query->sql, 'for update')) {
            $locks[] = $query->sql;
        }
    });
    inSchool($a, fn (): array => app(SaveEmergencyContacts::class)->handle($student, [['name' => 'Ugyen', 'phone' => '77112200']]));

    expect($locks[0] ?? '')->toContain('from "students"');
});
