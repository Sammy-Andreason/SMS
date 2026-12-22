<?php

declare(strict_types=1);

use App\Modules\People\Actions\ConfirmStudentImport;
use App\Modules\People\Actions\SaveEmergencyContacts;
use App\Modules\People\Actions\StartStudentImport;
use App\Modules\People\Dzongkhag;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Gender;
use App\Modules\People\GuardianRole;
use App\Modules\People\Import\ImportTemplate;
use App\Modules\People\Import\StudentSheetReader;
use App\Modules\People\Jobs\CommitStudentImport;
use App\Modules\People\Jobs\ExpireStudentImports;
use App\Modules\People\Jobs\ValidateStudentImport;
use App\Modules\People\Livewire\ImportStudents;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\People\Models\StudentEmergencyContact;
use App\Modules\People\Models\StudentImport;
use App\Modules\People\StudentImportStatus;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Identity\ContactDirectory;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\WithSchoolContext;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Support\ActsInSchool;
use Tests\Support\XlsxFormulas;

// The school's today is held at 14 November 2026 (noon in Thimphu), inside the current 2026 year. Uploads are kept
// on a fake of the private disk (one per parallel process), not in storage/app/private.
beforeEach(function (): void {
    http()->travelTo(CarbonImmutable::parse('2026-11-14 12:00:00', 'Asia/Thimphu'));
    Storage::fake(StudentImport::UPLOAD_DISK);
});

afterEach(function (): void {
    ActsInSchool::none();
    importTempFiles();
});

/**
 * A new temporary .xlsx path, removed after the test (with the empty file tempnam() made for it); with no
 * argument, removes every one made so far.
 */
function importTempFiles(?string $prefix = null): string
{
    /** @var list<string> $made */
    static $made = [];

    if ($prefix === null) {
        foreach ($made as $file) {
            @unlink($file);
        }
        $made = [];

        return '';
    }

    $base = (string) tempnam(sys_get_temp_dir(), $prefix);
    array_push($made, $base, $base.'.xlsx');

    return $base.'.xlsx';
}

/**
 * In $school: a current 2026 year with V-A, V-B and VI-A.
 *
 * @return array{year: AcademicYear, five: SchoolClass, six: SchoolClass, va: Section, vb: Section, via: Section}
 */
function importSetup(School $school): array
{
    return inSchool($school, function (): array {
        ['year' => $year, 'five' => $five] = yearAndClassV('2026-01-01', '2026-12-31');
        $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);

        return [
            'year' => $year, 'five' => $five, 'six' => $six,
            'va' => sectionIn($year, $five, 'A'), 'vb' => sectionIn($year, $five, 'B'), 'via' => sectionIn($year, $six, 'A'),
        ];
    });
}

/**
 * One row of the template, by column name, with the required fields filled in (a father with a phone of his own,
 * and an email made from it unless given); $fields overrides.
 *
 * @param  array<string, mixed>  $fields
 * @return array<string, mixed>
 */
function importRow(array $fields = []): array
{
    static $n = 0;
    $n = is_int($n) ? $n + 1 : 1;

    $row = [
        'admission_no' => 'ADM-'.$n,
        'first_name' => 'Pema',
        'last_name' => 'Dorji',
        'class' => 'V',
        'section' => 'A',
        'father_name' => 'Karma Dorji',
        'father_phone' => sprintf('17%06d', $n),
        ...$fields,
    ];

    // Every parent has an email: the father's follows his phone, so siblings' rows sharing a phone share it too.
    $phone = $row['father_phone'];
    if (! array_key_exists('father_email', $fields) && is_scalar($phone) && $phone !== '') {
        $row['father_email'] = 'father'.substr((string) preg_replace('/\D/', '', (string) $phone), -8).'@example.com';
    }

    return $row;
}

/**
 * A row of cells, each date written as Excel writes one: a number with a date format.
 *
 * @param  array<int, string|int|float|DateTimeInterface|null>  $cells
 */
function styledRow(array $cells): Row
{
    $styles = [];
    foreach ($cells as $index => $value) {
        if ($value instanceof DateTimeInterface) {
            $styles[$index] = (new Style)->withFormat('dd/mm/yyyy');
        }
    }

    return Row::fromValuesWithStyles($cells, $styles);
}

/**
 * An .xlsx file (openspout's writer), the header row then each row's values in the header's order.
 *
 * @param  list<array<string, mixed>|list<mixed>>  $rows  a list row is written as given (cells in order)
 * @param  list<string>|null  $header  the header row as written (default: the template's)
 */
function xlsxFile(array $rows, ?array $header = null): string
{
    $header ??= ImportTemplate::columns();
    $path = importTempFiles('import-test-');

    $writer = new Writer;
    $writer->openToFile($path);
    $cell = fn (mixed $value): string|int|float|DateTimeInterface|null => is_string($value) || is_int($value) || is_float($value) || $value instanceof DateTimeInterface ? $value : null;
    $writer->addRow(Row::fromValues(array_map($cell, $header)));
    foreach ($rows as $row) {
        if (array_is_list($row)) {
            $writer->addRow(styledRow(array_map($cell, $row)));

            continue;
        }

        $cells = [];
        foreach ($header as $column) {
            $key = strtolower((string) preg_replace('/\s+/', '_', trim($column)));
            $cells[] = $cell($row[$key] ?? null);
        }
        $writer->addRow(styledRow($cells));
    }
    $writer->close();

    return $path;
}

/**
 * @param  list<array<string, mixed>|list<mixed>>  $rows
 * @param  list<string>|null  $header
 */
function xlsxUpload(array $rows, ?array $header = null): UploadedFile
{
    return new UploadedFile(xlsxFile($rows, $header), 'students.xlsx', null, null, true);
}

/**
 * Uploads $rows into $school as a new user and validates them (the jobs run inline on the sync queue).
 *
 * @param  list<array<string, mixed>|list<mixed>>  $rows
 * @param  list<string>|null  $header
 */
function uploadImport(School $school, array $rows, ?array $header = null): StudentImport
{
    $user = User::factory()->create();

    return inSchool($school, fn (): StudentImport => app(StartStudentImport::class)->handle(xlsxUpload($rows, $header), $user->id)->refresh());
}

function commitImport(School $school, StudentImport $import): StudentImport
{
    return inSchool($school, function () use ($import): StudentImport {
        app(ConfirmStudentImport::class)->handle($import);

        return $import->refresh();
    });
}

/**
 * The import's errors as row number => messages.
 *
 * @return array<int, list<string>>
 */
function importErrors(StudentImport $import): array
{
    $errors = [];
    foreach ($import->errors as $row => $messages) {
        $errors[(int) $row] = $messages;
    }

    return $errors;
}

/** An Action's message for an import column, as the row error shows it. */
function columnError(string $column, string $key): string
{
    return __('people.import.error.invalid', ['column' => $column, 'message' => __($key)]);
}

it('imports students, enrols them for the current year and links guardians', function (): void {
    [$a] = twoSchools();
    $setup = importSetup($a);

    $import = uploadImport($a, [
        importRow([
            'admission_no' => 'A-001', 'first_name' => 'Pema', 'last_name' => 'Dorji', 'date_of_birth' => '2015-03-02',
            'gender' => 'Female', 'cid' => '1120 3344 556', 'nationality' => 'Bhutanese', 'emis_code' => 'EMIS-1',
            'previous_school' => 'Hillside Primary', 'previous_grade' => 'IV', 'present_village' => 'Babesa', 'present_gewog' => 'Chang',
            'present_dzongkhag' => 'Thimphu', 'permanent_dzongkhag' => 'Samdrup Jongkhar', 'application_date' => '03/01/2026', 'application_no' => 'APP-7',
            'class' => 'v', 'section' => 'a',
            'emergency_name' => 'Tandin Om', 'emergency_relationship' => 'aunt', 'emergency_phone' => '17 99 88 77',
            'father_name' => 'Karma Dorji', 'father_email' => 'Karma@Example.com', 'father_phone' => '17123456', 'father_cid' => '1130 0000 001', 'father_occupation' => 'Farmer',
            'mother_name' => 'Sonam Choden', 'mother_phone' => '77123456', 'mother_email' => 'sonam.choden@example.com',
        ]),
        importRow([
            'admission_no' => 'A-002', 'first_name' => 'Tashi', 'last_name' => 'Wangmo', 'date_of_birth' => '14/02/2014',
            'class' => 'VI', 'section' => 'A', 'father_name' => '', 'father_phone' => '',
            'guardian_name' => 'Dechen Zam', 'guardian_relationship' => 'Aunt', 'guardian_email' => 'dechen@example.com',
        ]),
    ]);

    expect($import->status)->toBe(StudentImportStatus::Validated)
        ->and(importErrors($import))->toBe([])
        ->and($import->summary)->toMatchArray(['students' => 2, 'guardians_new' => 3, 'guardians_reused' => 0]);

    $import = commitImport($a, $import);

    expect($import->status)->toBe(StudentImportStatus::Committed)
        ->and($import->committed_at)->not->toBeNull();

    inSchool($a, function () use ($setup): void {
        $pema = Student::query()->where('admission_no', 'A-001')->firstOrFail();
        expect($pema->first_name)->toBe('Pema')
            ->and($pema->last_name)->toBe('Dorji')
            ->and($pema->date_of_birth?->toDateString())->toBe('2015-03-02')
            ->and($pema->gender)->toBe(Gender::Female)
            ->and($pema->cidIs('11203344556'))->toBeTrue()
            ->and($pema->nationality)->toBe('Bhutanese')
            ->and($pema->emis_code)->toBe('EMIS-1')
            ->and($pema->previous_school)->toBe('Hillside Primary')
            ->and($pema->previous_grade)->toBe('IV')
            ->and($pema->present_village)->toBe('Babesa')
            ->and($pema->present_gewog)->toBe('Chang')
            ->and($pema->present_dzongkhag)->toBe(Dzongkhag::Thimphu)
            ->and($pema->permanent_dzongkhag)->toBe(Dzongkhag::SamdrupJongkhar)
            ->and($pema->application_date?->toDateString())->toBe('2026-01-03')
            ->and($pema->application_no)->toBe('APP-7');

        $emergency = StudentEmergencyContact::query()->where('student_id', $pema->id)->sole();
        expect([$emergency->name, $emergency->relationship, $emergency->phone])->toBe(['Tandin Om', 'aunt', '+97517998877']);

        $enrolment = Enrolment::query()->where('student_id', $pema->id)->sole();
        expect($enrolment->academic_year_id)->toBe($setup['year']->id)
            ->and($enrolment->class_id)->toBe($setup['five']->id)
            ->and($enrolment->status)->toBe(EnrolmentStatus::Active)
            // The school's today, kept within the year.
            ->and($enrolment->joined_on->toDateString())->toBe('2026-11-14');
        expect(EnrolmentPlacement::query()->where('enrolment_id', $enrolment->id)->sole()->section_id)->toBe($setup['va']->id);

        $link = fn (string $role): GuardianStudent => GuardianStudent::query()->where('student_id', $pema->id)->where('role', $role)->sole();
        $guardian = fn (string $role): Guardian => Guardian::query()->whereKey($link($role)->guardian_id)->sole();
        expect(GuardianStudent::query()->where('student_id', $pema->id)->count())->toBe(2)
            ->and($guardian('father')->name)->toBe('Karma Dorji')
            ->and($guardian('father')->email)->toBe('karma@example.com')
            ->and($guardian('father')->phone)->toBe('+97517123456')
            ->and($guardian('father')->cidIs('11300000001'))->toBeTrue()
            ->and($guardian('father')->occupation)->toBe('Farmer')
            // The first slot with a phone or email is the primary guardian.
            ->and($link('father')->is_primary)->toBeTrue()
            ->and($link('mother')->is_primary)->toBeFalse()
            ->and($guardian('mother')->phone)->toBe('+97577123456');

        $tashi = Student::query()->where('admission_no', 'A-002')->firstOrFail();
        expect($tashi->date_of_birth?->toDateString())->toBe('2014-02-14');
        expect(Enrolment::query()->where('student_id', $tashi->id)->sole()->class_id)->toBe($setup['six']->id);
        $only = GuardianStudent::query()->where('student_id', $tashi->id)->sole();
        expect([$only->role, $only->relationship, $only->is_primary])->toBe([GuardianRole::Guardian, 'Aunt', true])
            ->and(StudentEmergencyContact::query()->where('student_id', $tashi->id)->count())->toBe(0);
    });
});

it('normalizes header case and spacing', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $header = [' Admission No ', 'First Name', 'LAST_NAME', 'Class', ' section', 'Father  Name', 'father phone', ' Father EMAIL'];
    $import = uploadImport($a, [['B-1', 'Pema', 'Dorji', 'V', 'A', 'Karma', '17123456', 'karma@example.com']], $header);

    expect(importErrors($import))->toBe([])
        ->and($import->status)->toBe(StudentImportStatus::Validated)
        ->and($import->summary['students'] ?? null)->toBe(1);
});

it('reports a missing required column and an unknown column on the header row', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $import = uploadImport($a, [['B-1', 'Pema', 'V', 'A', 'Karma', 'x']], ['admission_no', 'first_name', 'class', 'section', 'father_name', 'nickname']);

    expect($import->status)->toBe(StudentImportStatus::Failed)
        ->and(importErrors($import))->toBe([1 => [
            __('people.import.error.missing_column', ['column' => 'last_name']),
            __('people.import.error.unknown_column', ['column' => 'F']),
        ]]);
});

it('skips blank trailing rows', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $blank = array_fill(0, count(ImportTemplate::columns()), null);
    $spaces = array_fill(0, count(ImportTemplate::columns()), '  ');
    $import = uploadImport($a, [importRow(), $blank, $spaces, $blank]);

    expect(importErrors($import))->toBe([])
        ->and($import->summary['students'] ?? null)->toBe(1);
});

it('flags a duplicate admission_no within the file', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $import = uploadImport($a, [importRow(['admission_no' => 'D-1']), importRow(['admission_no' => 'D-2']), importRow(['admission_no' => ' D-1 '])]);

    expect($import->status)->toBe(StudentImportStatus::Failed)
        ->and(importErrors($import))->toBe([4 => [__('people.import.error.duplicate_in_file', ['column' => 'admission_no', 'row' => 2])]]);
});

it('flags an admission_no or CID that already exists in the school', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    saveStudent($a, ['first_name' => 'Old', 'last_name' => 'One', 'admission_no' => 'E-1']);
    saveStudent($a, ['first_name' => 'Old', 'last_name' => 'Two', 'admission_no' => 'E-2', 'cid' => '11500000001']);

    $import = uploadImport($a, [
        importRow(['admission_no' => 'E-1']),
        importRow(['admission_no' => 'E-3', 'cid' => '115 0000 0001']),
        importRow(['admission_no' => 'E-4', 'cid' => '11500000009']),
        importRow(['admission_no' => 'E-5', 'cid' => '11500000009']),
    ]);

    expect(importErrors($import))->toBe([
        2 => [columnError('admission_no', 'people.student.admission_no_taken')],
        3 => [columnError('cid', 'people.student.cid_taken')],
        5 => [__('people.import.error.duplicate_in_file', ['column' => 'cid', 'row' => 4])],
    ]);
});

it('does not see another school\'s CID or admission_no as a duplicate', function (): void {
    [$a, $b] = twoSchools();
    importSetup($a);
    saveStudent($b, ['first_name' => 'Other', 'last_name' => 'School', 'admission_no' => 'F-1', 'cid' => '11600000001']);

    $import = uploadImport($a, [importRow(['admission_no' => 'F-1', 'cid' => '11600000001'])]);

    expect(importErrors($import))->toBe([])
        ->and(commitImport($a, $import)->status)->toBe(StudentImportStatus::Committed);
    expect(inSchool($a, fn () => Student::query()->where('admission_no', 'F-1')->count()))->toBe(1)
        ->and(inSchool($b, fn () => Student::query()->where('admission_no', 'F-1')->count()))->toBe(1);
});

it('normalizes mixed phone formats and numeric cells', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $phones = ['17 12 34 56', '17-123-456', '+97517123456', 17123456.0, 17123456];
    $rows = [];
    foreach ($phones as $i => $phone) {
        // A numeric admission number and section cell too: 1001 is "1001", not "1001.0".
        $rows[] = importRow(['admission_no' => 1001 + $i, 'father_phone' => $phone]);
    }

    $import = uploadImport($a, $rows);
    expect(importErrors($import))->toBe([])
        ->and($import->summary)->toMatchArray(['students' => 5, 'guardians_new' => 1]);

    commitImport($a, $import);

    inSchool($a, function (): void {
        $guardian = Guardian::query()->sole();
        expect($guardian->phone)->toBe('+97517123456')
            ->and(GuardianStudent::query()->where('guardian_id', $guardian->id)->count())->toBe(5)
            ->and(Student::query()->orderBy('admission_no')->pluck('admission_no')->all())->toBe(['1001', '1002', '1003', '1004', '1005']);
    });
});

it('reads a formula cell as the result Excel saved, not its formula (phase C review I4)', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    $path = xlsxFile([importRow(['admission_no' => '=1000+1', 'father_phone' => '="17"&"123456"'])]);
    XlsxFormulas::cacheResults($path, [1001, '17123456']);

    $user = User::factory()->create();
    $import = inSchool($a, fn (): StudentImport => app(StartStudentImport::class)->handle(new UploadedFile($path, 'students.xlsx', null, null, true), $user->id)->refresh());
    expect(importErrors($import))->toBe([]);
    commitImport($a, $import);

    inSchool($a, function (): void {
        expect(Student::query()->sole()->admission_no)->toBe('1001')
            ->and(Guardian::query()->sole()->phone)->toBe('+97517123456');
    });
});

it('reports a bad phone as a row error', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $import = uploadImport($a, [importRow(['father_phone' => '1234']), importRow(['mother_name' => 'Sonam', 'mother_email' => 'not-an-email']), importRow(['emergency_name' => 'Tandin', 'emergency_phone' => '99'])]);

    expect(importErrors($import))->toBe([
        2 => [columnError('father_phone', 'people.guardian.phone_invalid')],
        3 => [columnError('mother_email', 'people.guardian.email_invalid')],
        4 => [columnError('emergency_phone', 'people.emergency_contact.phone_invalid')],
    ]);
});

it('creates one guardian for siblings on different rows', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    // A guardian the school already has, by email: reused without asking (the import cannot confirm per row).
    $known = inSchool($a, fn () => Guardian::factory()->create(['name' => 'Sonam Choden', 'email' => 'sonam@example.com', 'phone' => null]));

    $import = uploadImport($a, [
        importRow(['father_phone' => '17111111', 'father_email' => 'karma@example.com', 'mother_name' => 'Sonam', 'mother_email' => 'sonam@example.com']),
        // The sibling's father by phone (every parent now has an email too), then by email only.
        importRow(['father_phone' => '+975 17111111', 'father_email' => 'karma@example.com']),
        importRow(['father_phone' => '', 'father_email' => 'KARMA@example.com', 'mother_name' => 'Sonam', 'mother_email' => 'sonam@example.com']),
    ]);

    expect(importErrors($import))->toBe([])
        ->and($import->summary)->toMatchArray(['students' => 3, 'guardians_new' => 1, 'guardians_reused' => 1]);

    commitImport($a, $import);

    inSchool($a, function () use ($known): void {
        expect(Guardian::query()->count())->toBe(2);
        $karma = Guardian::query()->where('phone', '+97517111111')->sole();
        expect($karma->email)->toBe('karma@example.com')
            ->and(GuardianStudent::query()->where('guardian_id', $karma->id)->count())->toBe(3)
            ->and(GuardianStudent::query()->where('guardian_id', $known->id)->where('role', 'mother')->count())->toBe(2);
    });
});

it('reports a guardian whose phone matches one guardian and email another', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    inSchool($a, function (): void {
        Guardian::factory()->create(['phone' => '+97517222222', 'email' => null]);
        Guardian::factory()->create(['phone' => null, 'email' => 'other@example.com']);
        Guardian::factory()->create(['phone' => '+97517333333', 'email' => 'third@example.com']);
    });

    $import = uploadImport($a, [
        importRow(['father_phone' => '17222222', 'father_email' => 'other@example.com']),
        // One guardian, whose email differs from the one given.
        importRow(['father_phone' => '17333333', 'father_email' => 'new@example.com']),
        // Within the file: row 5 says the same phone as row 4 with another email.
        importRow(['father_phone' => '17444444', 'father_email' => 'four@example.com']),
        importRow(['father_phone' => '17444444', 'father_email' => 'five@example.com']),
    ]);

    $mismatch = columnError('father_phone', 'people.guardian.contact_mismatch');
    expect(importErrors($import))->toBe([2 => [$mismatch], 3 => [$mismatch], 5 => [$mismatch]]);
});

it('needs one parent or guardian with a name and a contact, a name for each one given, and one person per slot', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $import = uploadImport($a, [
        // A father with no phone or email, and nobody else.
        importRow(['father_phone' => '']),
        // A mother's phone and email without her name.
        importRow(['mother_phone' => '17666666', 'mother_email' => 'mother@example.com']),
        // The same person as father and mother.
        importRow(['father_phone' => '17555555', 'mother_name' => 'Sonam', 'mother_phone' => '17555555', 'mother_email' => 'father17555555@example.com']),
        // Only the Guardian slot, by email: enough.
        importRow(['father_name' => '', 'father_phone' => '', 'guardian_name' => 'Dechen', 'guardian_email' => 'dechen@example.com']),
    ]);

    expect(importErrors($import))->toBe([
        2 => [columnError('father_email', 'people.guardian.email_required'), __('people.import.error.guardian_required')],
        3 => [__('people.import.error.required', ['column' => 'mother_name'])],
        4 => [columnError('mother_phone', 'people.guardian.same_as_other_slot')],
    ]);
});

it('refuses an import row whose guardian has no email, naming the column', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $import = uploadImport($a, [
        importRow(['father_email' => '']),
        importRow(['mother_name' => 'Sonam', 'mother_phone' => '17999001']),
        importRow(),
    ]);

    $required = columnError('father_email', 'people.guardian.email_required');
    expect(importErrors($import))->toBe([
        2 => [$required],
        3 => [columnError('mother_email', 'people.guardian.email_required')],
    ]);
});

it('reuses a parent by CID across siblings, and reports a CID that belongs to another guardian', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    saveGuardian($a, ['name' => 'Known', 'phone' => '17400003', 'email' => 'father17400003@example.com', 'cid' => '11400000003']);

    $import = uploadImport($a, [
        importRow(['father_cid' => '11400000001', 'father_phone' => '17400001']),
        // The same father by his CID and email, without his phone; the mother is the other contact for this sibling.
        importRow(['father_cid' => '114 0000 0001', 'father_phone' => '', 'father_email' => 'father17400001@example.com', 'mother_name' => 'Sonam', 'mother_phone' => '17400002', 'mother_email' => 'sonam@example.com']),
    ]);
    expect(importErrors($import))->toBe([])
        ->and($import->summary)->toMatchArray(['guardians_new' => 2, 'guardians_reused' => 0]);
    commitImport($a, $import);
    expect(inSchool($a, fn () => GuardianStudent::query()->where('guardian_id', Guardian::query()->where('phone', '+97517400001')->sole()->id)->count()))->toBe(2);

    $refused = uploadImport($a, [importRow(['father_phone' => '17400003', 'father_cid' => '11400000009'])]);
    expect(importErrors($refused))->toBe([2 => [columnError('father_cid', 'people.guardian.cid_mismatch')]]);
});

it('flags an EMIS code or application number given twice or already the school\'s', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    saveStudent($a, ['first_name' => 'Old', 'last_name' => 'One', 'admission_no' => 'U-0', 'emis_code' => 'EM-0', 'application_no' => 'AP-0']);

    $import = uploadImport($a, [
        importRow(['emis_code' => 'EM-0', 'application_no' => 'AP-0']),
        importRow(['emis_code' => 'EM-1', 'application_no' => 'AP-1']),
        importRow(['emis_code' => 'EM-1', 'application_no' => 'AP-1']),
    ]);

    expect(importErrors($import))->toBe([
        2 => [columnError('emis_code', 'people.student.emis_code_taken'), columnError('application_no', 'people.student.application_no_taken')],
        4 => [
            __('people.import.error.duplicate_in_file', ['column' => 'emis_code', 'row' => 3]),
            __('people.import.error.duplicate_in_file', ['column' => 'application_no', 'row' => 3]),
        ],
    ]);
});

it('reports missing required fields', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $import = uploadImport($a, [importRow(['admission_no' => '', 'first_name' => ' ', 'last_name' => null, 'class' => '', 'section' => '', 'father_name' => '', 'father_phone' => '', 'gender' => 'male'])]);

    $required = fn (string $column): string => __('people.import.error.required', ['column' => $column]);
    expect(importErrors($import))->toBe([2 => [
        $required('admission_no'), $required('first_name'), $required('last_name'), $required('class'), $required('section'),
        __('people.import.error.guardian_required'),
    ]]);
});

it('reports an unknown class or section', function (): void {
    [$a] = twoSchools();
    $setup = importSetup($a);
    inSchool($a, function () use ($setup): void {
        $setup['vb']->forceFill(['status' => SectionStatus::Void])->save();
        $setup['six']->forceFill(['archived_at' => now()])->save();
        // A section of an upcoming year is not the current year's.
        $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        sectionIn($next, SchoolClass::factory()->create(['name' => 'VII', 'position' => 9]), 'A');
    });

    $import = uploadImport($a, [
        importRow(['class' => 'IX', 'section' => 'A']),
        importRow(['class' => 'V', 'section' => 'Z']),
        importRow(['class' => 'V', 'section' => 'B']),
        importRow(['class' => 'VI', 'section' => 'A']),
        importRow(['class' => 'VII', 'section' => 'A']),
    ]);

    $unknown = [__('people.import.error.unknown_section')];
    expect(importErrors($import))->toBe([2 => $unknown, 3 => $unknown, 4 => $unknown, 5 => $unknown, 6 => $unknown]);
});

it('fails the whole file when the school has no current year', function (): void {
    [$a] = twoSchools();

    $import = uploadImport($a, [importRow()]);

    expect($import->status)->toBe(StudentImportStatus::Failed)
        ->and(importErrors($import))->toBe([1 => [__('people.import.error.no_current_year')]]);
});

it('fails a file that is not a workbook, and deletes every upload once parsed', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    $user = User::factory()->create();

    $junk = UploadedFile::fake()->createWithContent('students.xlsx', 'not a zip');
    $import = inSchool($a, fn (): StudentImport => app(StartStudentImport::class)->handle($junk, $user->id)->refresh());

    expect($import->status)->toBe(StudentImportStatus::Failed)
        ->and(importErrors($import))->toBe([1 => [__('people.import.error.unreadable')]])
        ->and($import->rows)->toBeNull();

    $good = uploadImport($a, [importRow()]);
    foreach ([$import, $good] as $done) {
        expect(Storage::disk(StudentImport::UPLOAD_DISK)->exists($done->uploadPath()))->toBeFalse();
    }
});

it('shows row errors on the screen and the import button only when error-free', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    ActsInSchool::setupAdmin($a);

    $upload = fn (string $path): UploadedFile => UploadedFile::fake()->createWithContent('students.xlsx', (string) file_get_contents($path));

    $screen = Livewire::test(ImportStudents::class);
    $screen->set('file', $upload(xlsxFile([importRow(['father_phone' => '1234'])])));
    $temporary = $screen->get('file');
    expect($temporary)->toBeInstanceOf(TemporaryUploadedFile::class);
    assert($temporary instanceof TemporaryUploadedFile);
    expect($temporary->exists())->toBeTrue();
    $screen->call('checkFile');
    // Livewire's own copy of the upload holds CIDs too: gone once the import has it.
    expect($temporary->exists())->toBeFalse();
    $screen->assertSee(columnError('father_phone', 'people.guardian.phone_invalid'));
    $screen->assertDontSee(trans_choice('people.import.commit', 1, ['count' => 1]));

    $failedId = $screen->get('importId');
    expect($failedId)->toBeString();

    // Fixed, uploaded again: a new import, error-free, with its summary and the button.
    $screen->set('file', $upload(xlsxFile([importRow(['admission_no' => 'S-1', 'father_phone' => '17123456'])])));
    $screen->call('checkFile');
    $screen->assertDontSee(columnError('father_phone', 'people.guardian.phone_invalid'));
    $screen->assertSee(trans_choice('people.import.commit', 1, ['count' => 1]));
    $screen->assertSee(__('people.import.summary', ['students' => 1, 'new' => 1, 'reused' => 0]));
    expect($screen->get('importId'))->not->toBe($failedId);

    // The button asks first; nothing is imported until confirmed. The screen never loads the encrypted rows.
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $screen->call('askCommit');
    expect(array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "student_imports"') && (str_contains($sql, 'select *') || str_contains($sql, '"rows"')))))->toBe([]);
    $screen->assertSee(__('people.import.commit_confirm', ['count' => 1]));
    expect(inSchool($a, fn () => Student::query()->count()))->toBe(0);

    $screen->call('confirmImport');
    $screen->assertSee(trans_choice('people.import.committed', 1, ['count' => 1]));
    expect(inSchool($a, fn () => Student::query()->where('admission_no', 'S-1')->count()))->toBe(1);
});

it('re-checks people.student.import on every request and keeps the import id locked', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    ActsInSchool::setupAdmin($a);
    $screen = Livewire::test(ImportStudents::class);

    // The admin loses the permission between requests.
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Facilitator));
    $screen->call('askCommit')->assertForbidden();

    ActsInSchool::setupAdmin($a);
    expect(fn () => Livewire::test(ImportStudents::class)->set('importId', (string) Str::uuid()))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('serves the template with the exact header row', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    ActsInSchool::setupAdmin($a);

    Livewire::test(ImportStudents::class)->call('downloadTemplate')->assertFileDownloaded(ImportTemplate::FILENAME);

    $response = ImportTemplate::download();
    $path = importTempFiles('template-');
    ob_start();
    $response->sendContent();
    file_put_contents($path, (string) ob_get_clean());

    $reader = new Reader;
    $reader->open($path);
    $header = null;
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $header = $row->toArray();
            break 2;
        }
    }
    $reader->close();

    expect($header)->toBe([
        'admission_no', 'first_name', 'last_name', 'date_of_birth', 'gender', 'cid', 'nationality', 'emis_code',
        'passport_no', 'previous_school', 'previous_grade',
        'present_village', 'present_gewog', 'present_dzongkhag', 'permanent_village', 'permanent_gewog', 'permanent_dzongkhag',
        'application_date', 'application_no', 'class', 'section', 'joining_date',
        'emergency_name', 'emergency_relationship', 'emergency_phone',
        'father_name', 'father_relationship', 'father_cid', 'father_occupation', 'father_phone', 'father_email',
        'mother_name', 'mother_relationship', 'mother_cid', 'mother_occupation', 'mother_phone', 'mother_email',
        'guardian_name', 'guardian_relationship', 'guardian_cid', 'guardian_occupation', 'guardian_phone', 'guardian_email',
    ]);
});

it('saves nothing until commit and refuses to commit with errors', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $clean = uploadImport($a, [importRow(['father_phone' => '17123456'])]);
    $failed = uploadImport($a, [importRow(), importRow(['class' => 'IX'])]);

    inSchool($a, function (): void {
        expect(Student::query()->count())->toBe(0)
            ->and(Guardian::query()->count())->toBe(0)
            ->and(Enrolment::query()->count())->toBe(0);
    });

    expect(refusedWith(fn () => commitImport($a, $failed)))->toBe('import|people.import.not_ready');

    // The job itself does nothing for an import that was not confirmed, or has errors.
    inSchool($a, function () use ($clean, $failed): void {
        app()->call([new CommitStudentImport($clean->id), 'handle']);
        app()->call([new CommitStudentImport($failed->id), 'handle']);
        expect(Student::query()->count())->toBe(0);
    });
    expect(inSchool($a, fn () => $clean->refresh()->status))->toBe(StudentImportStatus::Validated);
});

it('commits an import once, however often it is confirmed or its job runs', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $import = uploadImport($a, [importRow(['admission_no' => 'T-1'])]);
    $stale = inSchool($a, fn () => StudentImport::query()->findOrFail($import->id));

    commitImport($a, $import);
    // A second confirm from a page that still shows the import as validated.
    expect(refusedWith(fn () => inSchool($a, fn () => app(ConfirmStudentImport::class)->handle($stale))))->toBe('import|people.import.not_ready');
    inSchool($a, fn () => app()->call([new CommitStudentImport($import->id), 'handle']));

    expect(inSchool($a, fn () => Student::query()->where('admission_no', 'T-1')->count()))->toBe(1);
});

it('rolls the whole import back when an Action refuses a row at commit', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $import = uploadImport($a, [importRow(['admission_no' => 'R-1']), importRow(['admission_no' => 'R-2'])]);
    // Between validation and the commit, another student takes R-2.
    saveStudent($a, ['first_name' => 'Late', 'last_name' => 'Comer', 'admission_no' => 'R-2']);

    $import = commitImport($a, $import);

    expect($import->status)->toBe(StudentImportStatus::Failed)
        ->and(importErrors($import))->toBe([3 => [columnError('admission_no', 'people.student.admission_no_taken')]])
        ->and($import->rows)->toBeNull();
    expect(inSchool($a, fn () => Student::query()->pluck('admission_no')->all()))->toBe(['R-2']);
});

it('refuses to commit when the school has no current year any more', function (): void {
    [$a] = twoSchools();
    $setup = importSetup($a);

    $import = uploadImport($a, [importRow()]);
    inSchool($a, fn () => $setup['year']->forceFill(['status' => 'closed'])->save());

    $import = commitImport($a, $import);

    expect($import->status)->toBe(StudentImportStatus::Failed)
        ->and(importErrors($import))->toBe([1 => [__('people.import.error.no_current_year')]]);
    expect(inSchool($a, fn () => Student::query()->count()))->toBe(0);
});

it('runs validate and commit as jobs in the uploading school', function (): void {
    [$a, $b] = twoSchools();
    importSetup($a);
    importSetup($b);
    Queue::fake();

    $import = uploadImport($a, [importRow(['admission_no' => 'J-1'])]);

    /** Runs a pushed job as a worker would: no school current, the job's middleware sets its own. */
    $work = function (ValidateStudentImport|CommitStudentImport $job): void {
        app(CurrentSchool::class)->clear();
        (new WithSchoolContext)->handle($job, fn (ValidateStudentImport|CommitStudentImport $job): mixed => app()->call($job->handle(...)));
        expect(app(CurrentSchool::class)->get())->toBeNull();
    };

    $validate = Queue::pushed(ValidateStudentImport::class, fn (ValidateStudentImport $job): bool => $job->importId === $import->id)->sole();
    assert($validate instanceof ValidateStudentImport);
    expect($validate->schoolId)->toBe($a->id)
        ->and($validate->queue)->toBe(Queues::IMPORTS)
        ->and($import->status)->toBe(StudentImportStatus::Validating);
    $work($validate);

    $import = inSchool($a, fn () => StudentImport::query()->findOrFail($import->id));
    expect($import->status)->toBe(StudentImportStatus::Validated);
    inSchool($a, fn () => app(ConfirmStudentImport::class)->handle($import));

    $commit = Queue::pushed(CommitStudentImport::class)->sole();
    assert($commit instanceof CommitStudentImport);
    expect($commit->schoolId)->toBe($a->id)
        ->and($commit->queue)->toBe(Queues::IMPORTS);
    $work($commit);

    expect(inSchool($a, fn () => Student::query()->where('admission_no', 'J-1')->count()))->toBe(1)
        ->and(inSchool($b, fn () => Student::query()->count()))->toBe(0)
        ->and(inSchool($b, fn () => StudentImport::query()->count()))->toBe(0);
});

it('purges stored rows after commit and never stores CID in plain text', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    saveStudent($a, ['first_name' => 'Old', 'last_name' => 'One', 'admission_no' => 'P-0', 'cid' => '11700000002']);

    $import = uploadImport($a, [importRow(['admission_no' => 'P-1', 'cid' => '11700000001'])]);
    $failed = uploadImport($a, [importRow(['admission_no' => 'P-2', 'cid' => '11700000002'])]);

    /** @return array{rows: string|null, errors: string, summary: string} the columns as stored */
    $raw = function (StudentImport $import) use ($a): array {
        $row = inSchool($a, fn (): array => dbRow('select rows, errors::text as errors, summary::text as summary from student_imports where id = ?', [$import->id]));

        return [
            'rows' => is_string($row['rows'] ?? null) ? $row['rows'] : null,
            'errors' => is_string($row['errors'] ?? null) ? $row['errors'] : '',
            'summary' => is_string($row['summary'] ?? null) ? $row['summary'] : '',
        ];
    };

    $stored = $raw($import)['rows'];
    expect($stored)->toBeString()
        ->and(json_decode((string) $stored))->toBeNull()
        ->and((string) $stored)->not->toContain('11700000001');
    expect($raw($failed)['errors'].' '.$raw($failed)['summary'])->not->toContain('11700000002');
    // A failed import cannot be committed, so its rows are not kept.
    expect($raw($failed)['rows'])->toBeNull();

    commitImport($a, $import);
    expect($raw($import)['rows'])->toBeNull();
});

it('gives the import\'s guardian phone a login only in this school', function (): void {
    [$a, $b] = twoSchools();
    importSetup($a);
    $binder = app(IdentityBinder::class);

    // B: a guardian with email E, verified by U.
    $guardianB = inSchool($b, fn () => Guardian::factory()->create(['email' => 'e@example.com', 'phone' => null]));
    $u = $binder->onVerified(identifierOf('e@example.com'));

    // A imports a guardian with email E and a new phone P.
    commitImport($a, uploadImport($a, [importRow(['father_email' => 'e@example.com', 'father_phone' => '17900002'])]));
    $guardianA = inSchool($a, fn () => Guardian::query()->sole());

    // U is bound in A through the email U proved; P was never added to U.
    expect(collect(bindingsIn($a))->where('user_id', $u->id)->pluck('subject_id')->all())->toBe([$guardianA->id])
        ->and($u->identifiers()->pluck('value')->all())->toBe(['e@example.com']);

    // The holder of P is a new user, bound only in A.
    $u2 = $binder->onVerified(identifierOf('17900002'));
    expect($u2->id)->not->toBe($u->id)
        ->and(collect(app(ContactDirectory::class)->schoolsFor($u2))->pluck('school_id')->all())->toBe([$a->id]);
    inSchool($b, function () use ($u2, $guardianB): void {
        expect(DB::table('school_logins')->where('user_id', $u2->id)->count())->toBe(0)
            ->and(DB::table('school_logins')->where('guardian_id', $guardianB->id)->pluck('user_id')->all())->not->toContain($u2->id);
    });
});

it('refuses an upload that is not an .xlsx, and starts no import', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    ActsInSchool::setupAdmin($a);

    $screen = Livewire::test(ImportStudents::class);
    $screen->set('file', UploadedFile::fake()->createWithContent('students.csv', 'admission_no,first_name'));
    $screen->call('checkFile');
    $screen->assertHasErrors(['file']);
    $screen->call('checkFile');
    $screen->assertSee(__('people.import.file_required'));

    expect($screen->get('importId'))->toBeNull()
        ->and(inSchool($a, fn () => StudentImport::query()->count()))->toBe(0);
});

it('never quotes a cell in its errors, even in a shifted file or one with no header row', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    // No header row: the first student is read as the header.
    $headerless = uploadImport($a, [['H-1', 'Tashi', 'Dorji', '', '', '11800000001', 'V', 'A', 'Karma', 'Father']], ['H-0', 'Pema', 'Dorji', '', '', '11800000009', 'V', 'A', 'Karma', 'Father']);
    // A CID typed into the class column, and into the section column.
    $shifted = uploadImport($a, [importRow(['class' => '11800000002']), importRow(['section' => '11800000003'])]);

    foreach ([$headerless, $shifted] as $import) {
        expect($import->status)->toBe(StudentImportStatus::Failed)
            ->and((string) json_encode($import->errors))->not->toContain('1180000000');
    }
});

it('reads a date of birth from an Excel date cell or a bare date serial', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    // 42065 is 2 March 2015 as Excel counts days (a date typed into a cell with no date format).
    $import = uploadImport($a, [
        importRow(['admission_no' => 'DT-1', 'date_of_birth' => new DateTimeImmutable('2015-03-02')]),
        importRow(['admission_no' => 'DT-2', 'date_of_birth' => 42065]),
    ]);
    expect(importErrors($import))->toBe([]);
    commitImport($a, $import);

    expect(inSchool($a, fn () => Student::query()->orderBy('admission_no')->get()->map(fn (Student $student): ?string => $student->date_of_birth?->toDateString())->all()))
        ->toBe(['2015-03-02', '2015-03-02']);
});

it('marks an import failed when its job dies, and leaves one another run finished', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $stuck = fn (StudentImportStatus $status): StudentImport => inSchool($a, fn (): StudentImport => StudentImport::factory()->create(['status' => $status]));
    $validating = $stuck(StudentImportStatus::Validating);
    $committing = $stuck(StudentImportStatus::Committing);
    $committed = $stuck(StudentImportStatus::Committed);
    [$validate, $commit, $late] = inSchool($a, fn (): array => [
        new ValidateStudentImport($validating->id), new CommitStudentImport($committing->id), new CommitStudentImport($committed->id),
    ]);

    // As the worker calls it: outside the job's middleware, with no school current.
    app(CurrentSchool::class)->clear();
    foreach ([$validate, $commit, $late] as $job) {
        $job->failed(new RuntimeException('worker timed out'));
    }

    $status = fn (StudentImport $import): array => inSchool($a, fn (): array => [$import->refresh()->status, importErrors($import)]);
    expect($status($validating))->toBe([StudentImportStatus::Failed, [1 => [__('people.import.error.stopped')]]])
        ->and($status($committing))->toBe([StudentImportStatus::Failed, [1 => [__('people.import.error.stopped')]]])
        ->and($status($committed)[0])->toBe(StudentImportStatus::Committed);
    expect(app(CurrentSchool::class)->get())->toBeNull();
});

it('refuses a file with more rows than one commit can save in time', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $rows = [];
    for ($i = 0; $i <= StudentSheetReader::MAX_ROWS; $i++) {
        $rows[] = importRow();
    }
    $import = uploadImport($a, $rows);

    expect($import->status)->toBe(StudentImportStatus::Failed)
        ->and(importErrors($import))->toBe([1 => [__('people.import.error.too_many_rows', ['max' => StudentSheetReader::MAX_ROWS])]]);
});

it('expires an import not committed within 7 days, purging its rows, in its own school only', function (): void {
    [$a, $b] = twoSchools();
    importSetup($a);
    importSetup($b);

    $old = uploadImport($a, [importRow(['cid' => '11900000001'])]);
    $oldFailed = uploadImport($a, [importRow(['class' => 'IX'])]);
    $committed = commitImport($a, uploadImport($a, [importRow()]));
    $otherSchool = uploadImport($b, [importRow()]);

    // Eight days on, one more upload that is still fresh.
    http()->travel(8)->days();
    $fresh = uploadImport($a, [importRow()]);

    inSchool($a, fn () => ExpireStudentImports::dispatch());

    $state = fn (School $school, StudentImport $import): array => inSchool($school, function () use ($import): array {
        $import->refresh();

        return [$import->status, $import->rows === null, $import->expired_at !== null];
    });
    $expired = [StudentImportStatus::Failed, true, true];
    expect($state($a, $old))->toBe($expired)
        ->and(inSchool($a, fn () => importErrors($old->refresh())))->toBe([1 => [__('people.import.error.expired')]])
        // Failed with its row errors and holding nothing: its errors are kept.
        ->and($state($a, $oldFailed))->toBe([StudentImportStatus::Failed, true, false])
        ->and($state($a, $committed))->toBe([StudentImportStatus::Committed, true, false])
        ->and($state($a, $fresh))->toBe([StudentImportStatus::Validated, false, false])
        ->and($state($b, $otherSchool))->toBe([StudentImportStatus::Validated, false, false]);

    // An expired import can no longer be confirmed.
    expect(refusedWith(fn () => commitImport($a, $old)))->toBe('import|people.import.not_ready');
});

it('queues the expiry daily, once in every active school', function (): void {
    [$a, $b] = twoSchools();
    $inactive = School::factory()->create(['is_active' => false]);
    Queue::fake();

    $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => str_contains((string) $event->command, 'people:expire-imports'));
    expect($event)->toBeInstanceOf(Event::class);
    assert($event instanceof Event);
    expect((string) $event->command)->toContain('--all-schools')
        ->and($event->expression)->toBe('0 0 * * *');

    expect(Artisan::call('people:expire-imports', ['--all-schools' => true]))->toBe(0);

    $schools = [];
    foreach (Queue::pushed(ExpireStudentImports::class) as $job) {
        assert($job instanceof ExpireStudentImports);
        $schools[] = $job->schoolId;
    }
    sort($schools);
    $expected = [$a->id, $b->id];
    sort($expected);
    expect($schools)->toBe($expected)
        ->and($schools)->not->toContain($inactive->id);
    Queue::assertPushedOn(Queues::IMPORTS, ExpireStudentImports::class);
});

it('says how many students a file may hold before anything is uploaded', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    ActsInSchool::setupAdmin($a);

    $screen = Livewire::test(ImportStudents::class);
    $screen->assertSee(__('people.import.template_hint', ['max' => StudentSheetReader::MAX_ROWS]));
    expect(__('people.import.template_hint', ['max' => StudentSheetReader::MAX_ROWS]))->toContain((string) StudentSheetReader::MAX_ROWS);
});

it('expires a stuck import too, deleting its rows and any upload left on disk', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $stuck = function (StudentImportStatus $status, ?array $rows, bool $file) use ($a): StudentImport {
        return inSchool($a, function () use ($status, $rows, $file): StudentImport {
            $import = StudentImport::factory()->create(['status' => $status, 'rows' => $rows]);
            if ($file) {
                Storage::disk(StudentImport::UPLOAD_DISK)->put($import->uploadPath(), 'the upload');
            }

            return $import;
        });
    };
    $committing = $stuck(StudentImportStatus::Committing, [['row' => 2, 'fields' => ['cid' => '11900000001']]], false);
    $validating = $stuck(StudentImportStatus::Validating, null, true);
    // Failed with its row errors, holding nothing: left as it is.
    $failed = inSchool($a, fn (): StudentImport => StudentImport::factory()->create(['status' => StudentImportStatus::Failed, 'rows' => null, 'errors' => [2 => ['a row error']]]));

    http()->travel(8)->days();
    inSchool($a, fn () => ExpireStudentImports::dispatch());

    foreach ([$committing, $validating] as $import) {
        inSchool($a, fn () => $import->refresh());
        expect([$import->status, $import->rows, $import->expired_at !== null, importErrors($import)])
            ->toBe([StudentImportStatus::Failed, null, true, [1 => [__('people.import.error.expired')]]])
            ->and(Storage::disk(StudentImport::UPLOAD_DISK)->exists($import->uploadPath()))->toBeFalse();
    }
    inSchool($a, fn () => $failed->refresh());
    expect([importErrors($failed), $failed->expired_at])->toBe([[2 => ['a row error']], null]);
});

it('deletes the upload when a validation job dies or finds its import no longer validating', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    $disk = Storage::disk(StudentImport::UPLOAD_DISK);

    [$dying, $done] = inSchool($a, fn (): array => [
        StudentImport::factory()->create(['status' => StudentImportStatus::Validating, 'rows' => null]),
        StudentImport::factory()->create(['status' => StudentImportStatus::Failed, 'rows' => null]),
    ]);
    foreach ([$dying, $done] as $import) {
        $disk->put($import->uploadPath(), 'the upload');
    }
    [$dyingJob, $doneJob] = inSchool($a, fn (): array => [new ValidateStudentImport($dying->id), new ValidateStudentImport($done->id)]);

    app(CurrentSchool::class)->clear();
    $dyingJob->failed(new RuntimeException('worker killed'));
    inSchool($a, fn () => app()->call($doneJob->handle(...)));

    expect($disk->exists($dying->uploadPath()))->toBeFalse()
        ->and($disk->exists($done->uploadPath()))->toBeFalse()
        ->and(inSchool($a, fn () => $dying->refresh()->status))->toBe(StudentImportStatus::Failed);
});

it('refuses to validate or commit once the current year has ended, and enrols from the first day of a year not yet begun', function (): void {
    [$a, $b] = twoSchools();
    importSetup($a);
    $ended = [1 => [__('people.import.error.year_ended')]];

    // Validated in November, committed after the year's last day.
    $late = uploadImport($a, [importRow()]);
    http()->travelTo(CarbonImmutable::parse('2027-01-05 12:00:00', 'Asia/Thimphu'));
    expect(importErrors(commitImport($a, $late)))->toBe($ended);
    // And uploaded after it.
    expect(importErrors(uploadImport($a, [importRow()])))->toBe($ended);
    expect(inSchool($a, fn () => Student::query()->count()))->toBe(0);

    // A current year that starts after today: the joining date is its first day.
    http()->travelTo(CarbonImmutable::parse('2026-11-14 12:00:00', 'Asia/Thimphu'));
    inSchool($b, function (): void {
        $year = AcademicYear::factory()->current()->create(['starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        sectionIn($year, SchoolClass::factory()->create(['name' => 'V']), 'A');
    });
    commitImport($b, uploadImport($b, [importRow(['admission_no' => 'Y-1'])]));
    expect(inSchool($b, fn () => Enrolment::query()->sole()->joined_on->toDateString()))->toBe('2027-01-01');
});

it('refuses to commit when the current year changed after validation', function (): void {
    [$a] = twoSchools();
    $setup = importSetup($a);

    $import = uploadImport($a, [importRow()]);
    expect($import->summary['academic_year_id'] ?? null)->toBe($setup['year']->id);

    inSchool($a, function () use ($setup): void {
        $setup['year']->forceFill(['status' => 'closed'])->save();
        $next = AcademicYear::factory()->current()->create(['starts_on' => '2027-01-01', 'ends_on' => '2027-12-31']);
        sectionIn($next, $setup['five'], 'A');
    });

    expect(importErrors(commitImport($a, $import)))->toBe([1 => [__('people.import.error.year_changed')]])
        ->and(inSchool($a, fn () => Student::query()->count()))->toBe(0);
});

it('reads a bare number in a date column as an Excel date only when the cell is a number', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $import = uploadImport($a, [importRow(['date_of_birth' => '2015']), importRow(['date_of_birth' => '42065'])]);

    $invalid = [columnError('date_of_birth', 'people.student.date_of_birth_invalid')];
    expect(importErrors($import))->toBe([2 => $invalid, 3 => $invalid]);
});

it('refuses each kind of bad value with the same message as the Action that would save it', function (string $column, string|int $value): void {
    [$a] = twoSchools();
    importSetup($a);
    $value = (string) $value;

    // What the Action says about the value, alone.
    $error = match (true) {
        str_starts_with($column, 'father_') => guardianError($a, ['name' => 'Karma', substr($column, 7) => $value]),
        str_starts_with($column, 'emergency_') => (function () use ($a, $column, $value): ?FieldError {
            $student = saveStudent($a, ['first_name' => 'E', 'last_name' => 'C', 'admission_no' => 'EC-'.Str::random(6)]);
            try {
                inSchool($a, fn () => app(SaveEmergencyContacts::class)->handle($student, [['name' => 'Tandin', 'phone' => '17123456', substr($column, 10) => $value]]));
            } catch (FieldError $e) {
                return $e;
            }

            return null;
        })(),
        default => studentFieldError($a, ['first_name' => 'P', 'last_name' => 'D', 'admission_no' => 'PD-'.Str::random(6), $column => $value]),
    };
    expect($error)->toBeInstanceOf(FieldError::class);
    assert($error instanceof FieldError);

    // What the import says about the same cell.
    $import = uploadImport($a, [importRow([$column => $value])]);
    expect(importErrors($import)[2] ?? [])->toContain(columnError($column, $error->messageKey));
})->with([
    'date of birth' => ['date_of_birth', 'not a date'],
    'application date' => ['application_date', '31/02/2020'],
    'gender' => ['gender', 'unknown'],
    'student CID' => ['cid', str_repeat('1', 40)],
    'passport' => ['passport_no', str_repeat('P', 40)],
    'dzongkhag' => ['present_dzongkhag', 'Atlantis'],
    'nationality' => ['nationality', str_repeat('n', 300)],
    'guardian phone' => ['father_phone', '1234'],
    'guardian email' => ['father_email', 'not-an-email'],
    'guardian CID' => ['father_cid', str_repeat('2', 40)],
    'guardian occupation' => ['father_occupation', str_repeat('o', 300)],
    'emergency phone' => ['emergency_phone', '99'],
]);

it('commits with no savepoint per Action, only those that retry after a unique violation', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    $import = uploadImport($a, [importRow(), importRow(), importRow()]);

    $begun = 0;
    app('events')->listen(TransactionBeginning::class, function () use (&$begun): void {
        $begun++;
    });
    commitImport($a, $import);

    // The confirm, the commit and its all-rows savepoint; then per row only SaveGuardian::attempt and
    // LinkGuardian::link for the one guardian (Transactions::flat). Without flat it is about seven more per row.
    expect($begun)->toBe(3 + 3 * 2)
        ->and(inSchool($a, fn () => $import->refresh()->status))->toBe(StudentImportStatus::Committed);
});

it('deletes the stored upload when starting the import fails after the file was stored', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    $user = User::factory()->create();

    // The validation job cannot be queued: the transaction that created the import rolls back.
    $bus = Mockery::mock(Dispatcher::class);
    $bus->shouldReceive('dispatch')->andThrow(new RuntimeException('queue down'));
    app()->instance(Dispatcher::class, $bus);

    expect(fn () => inSchool($a, fn () => app(StartStudentImport::class)->handle(xlsxUpload([importRow()]), $user->id)))
        ->toThrow(RuntimeException::class, 'queue down');

    expect(inSchool($a, fn () => StudentImport::query()->count()))->toBe(0)
        ->and(Storage::disk(StudentImport::UPLOAD_DISK)->allFiles())->toBe([]);
});

it('refuses a workbook with a formula saved with no result, naming its cell (F2 fix round 1, I1)', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    // As openspout writes it: the formula with no result beside it (openspout would read it as 0).
    $path = xlsxFile([importRow(['admission_no' => '=1000+1'])]);

    $user = User::factory()->create();
    $import = inSchool($a, fn (): StudentImport => app(StartStudentImport::class)->handle(new UploadedFile($path, 'students.xlsx', null, null, true), $user->id)->refresh());
    expect($import->status)->toBe(StudentImportStatus::Failed)
        ->and(importErrors($import))->toBe([1 => [__('people.import.error.formula_unsaved', ['cell' => 'A2'])]]);
});

it('refuses a workbook with a formula whose saved result is empty, naming its cell (F2 fix round 2, I-A)', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    $path = xlsxFile([importRow(['admission_no' => '=1000+1'])]);
    XlsxFormulas::emptyResults($path);

    $user = User::factory()->create();
    $import = inSchool($a, fn (): StudentImport => app(StartStudentImport::class)->handle(new UploadedFile($path, 'students.xlsx', null, null, true), $user->id)->refresh());
    expect($import->status)->toBe(StudentImportStatus::Failed)
        ->and(importErrors($import))->toBe([1 => [__('people.import.error.formula_unsaved', ['cell' => 'A2'])]]);
});

it('reads a text formula with a long result as its text (F2 fix round 3, I-C)', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    $name = 'Karma '.str_repeat('Wangchuk ', 9).'Dorji';
    $path = xlsxFile([importRow(['father_name' => '=PROPER("x")'])]);
    XlsxFormulas::cacheResults($path, [$name]);

    $user = User::factory()->create();
    $import = inSchool($a, fn (): StudentImport => app(StartStudentImport::class)->handle(new UploadedFile($path, 'students.xlsx', null, null, true), $user->id)->refresh());
    expect(strlen($name))->toBeGreaterThan(64)
        ->and(importErrors($import))->toBe([]);
});

it('takes each student\'s joining day from the joining_date column, and today\'s when it is blank or left out (full test walk 1 M5)', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    // Y-m-d, DD/MM/YYYY and an Excel date cell are read; a blank cell keeps the day of the import.
    $import = uploadImport($a, [
        importRow(['admission_no' => 'J-1', 'joining_date' => '2026-02-02']),
        importRow(['admission_no' => 'J-2', 'joining_date' => '15/06/2026']),
        importRow(['admission_no' => 'J-3', 'joining_date' => new DateTimeImmutable('2026-03-09')]),
        importRow(['admission_no' => 'J-4', 'joining_date' => '']),
        // The year's first day and the school's today are the two ends.
        importRow(['admission_no' => 'J-5', 'joining_date' => '2026-01-01']),
        importRow(['admission_no' => 'J-6', 'joining_date' => '2026-11-14']),
    ]);
    expect(importErrors($import))->toBe([]);
    commitImport($a, $import);

    $joined = inSchool($a, fn (): array => Enrolment::query()->with(['student', 'placements'])->get()
        ->mapWithKeys(fn (Enrolment $enrolment): array => [$enrolment->student->admission_no => [$enrolment->joined_on->toDateString(), $enrolment->placements->sole()->starts_on->toDateString()]])->all());
    expect($joined)->toBe([
        'J-1' => ['2026-02-02', '2026-02-02'], 'J-2' => ['2026-06-15', '2026-06-15'], 'J-3' => ['2026-03-09', '2026-03-09'],
        'J-4' => ['2026-11-14', '2026-11-14'], 'J-5' => ['2026-01-01', '2026-01-01'], 'J-6' => ['2026-11-14', '2026-11-14'],
    ]);

    // A file made from the older template, with no such column, imports as before.
    $header = array_values(array_diff(ImportTemplate::columns(), ['joining_date']));
    $old = uploadImport($a, [importRow(['admission_no' => 'J-7'])], $header);
    expect(importErrors($old))->toBe([]);
    commitImport($a, $old);
    expect(inSchool($a, fn () => Enrolment::query()->whereHas('student', fn ($student) => $student->where('admission_no', 'J-7'))->sole()->joined_on->toDateString()))->toBe('2026-11-14');
});

it('reports a joining date that is not a date, is after today or is outside the current year as a row error, and saves nothing', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $import = uploadImport($a, [
        importRow(['joining_date' => 'last spring']),
        importRow(['joining_date' => '2026-11-15']),
        importRow(['joining_date' => '2025-12-31']),
        importRow(['joining_date' => '31/02/2026']),
        importRow(),
    ]);

    expect(importErrors($import))->toBe([
        2 => [columnError('joining_date', 'people.import.joining_date_invalid')],
        3 => [columnError('joining_date', 'people.import.joining_date_future')],
        4 => [columnError('joining_date', 'people.enrolment.date_outside_year')],
        5 => [columnError('joining_date', 'people.import.joining_date_invalid')],
    ])->and($import->isReady())->toBeFalse()
        ->and(inSchool($a, fn () => Student::query()->count()))->toBe(0);
    foreach (['people.import.joining_date_invalid', 'people.import.joining_date_future'] as $key) {
        expect(__($key))->not->toBe($key);
    }
    // The help text names the column and what a blank cell means.
    expect(__('people.import.template_hint', ['max' => 5]))->toContain('joining_date');
});
