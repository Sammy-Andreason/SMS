<?php

declare(strict_types=1);

use App\Modules\People\Actions\ConfirmStudentImport;
use App\Modules\People\Actions\StartStudentImport;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Gender;
use App\Modules\People\GuardianRole;
use App\Modules\People\Import\ImportTemplate;
use App\Modules\People\Import\StudentSheetReader;
use App\Modules\People\Jobs\CommitStudentImport;
use App\Modules\People\Jobs\ValidateStudentImport;
use App\Modules\People\Livewire\ImportStudents;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\People\Models\StudentImport;
use App\Modules\People\StudentImportStatus;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Authorization\Role;
use App\Platform\Identity\ContactDirectory;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\WithSchoolContext;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Support\ActsInSchool;

// The school's today is held at 14 November 2026 (noon in Thimphu), inside the current 2026 year. Uploads are kept
// on a fake of the private disk (one per parallel process), not in storage/app/private.
beforeEach(function (): void {
    http()->travelTo(CarbonImmutable::parse('2026-11-14 12:00:00', 'Asia/Thimphu'));
    Storage::fake(StartStudentImport::DISK);
});

afterEach(function (): void {
    ActsInSchool::none();
});

/**
 * In $school: a current 2026 year with V-A, V-B and VI-A.
 *
 * @return array{year: AcademicYear, five: SchoolClass, six: SchoolClass, va: Section, vb: Section, via: Section}
 */
function importSetup(School $school): array
{
    return inSchool($school, function (): array {
        $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);
        $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);

        return [
            'year' => $year, 'five' => $five, 'six' => $six,
            'va' => sectionIn($year, $five, 'A'), 'vb' => sectionIn($year, $five, 'B'), 'via' => sectionIn($year, $six, 'A'),
        ];
    });
}

/**
 * One row of the template, by column name, with the required fields filled in; $fields overrides.
 *
 * @param  array<string, mixed>  $fields
 * @return array<string, mixed>
 */
function importRow(array $fields = []): array
{
    static $n = 0;
    $n = is_int($n) ? $n + 1 : 1;

    return [
        'admission_no' => 'ADM-'.$n,
        'first_name' => 'Pema',
        'last_name' => 'Dorji',
        'class' => 'V',
        'section' => 'A',
        'guardian1_name' => 'Karma Dorji',
        'guardian1_relation' => 'Father',
        ...$fields,
    ];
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
    $header ??= ImportTemplate::COLUMNS;
    $path = tempnam(sys_get_temp_dir(), 'import-test-').'.xlsx';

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
            'gender' => 'Female', 'cid' => '1120 3344 556', 'class' => 'v', 'section' => 'a',
            'guardian1_name' => 'Karma Dorji', 'guardian1_relation' => 'Father', 'guardian1_email' => 'Karma@Example.com', 'guardian1_phone' => '17123456',
            'guardian2_name' => 'Sonam Choden', 'guardian2_relation' => 'mother', 'guardian2_phone' => '77123456',
        ]),
        importRow([
            'admission_no' => 'A-002', 'first_name' => 'Tashi', 'last_name' => 'Wangmo', 'date_of_birth' => '14/02/2014',
            'class' => 'VI', 'section' => 'A', 'guardian1_name' => 'Dechen Zam', 'guardian1_relation' => 'Guardian',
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
            ->and($pema->cidIs('11203344556'))->toBeTrue();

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
            // guardian1 is the primary guardian.
            ->and($link('father')->is_primary)->toBeTrue()
            ->and($link('mother')->is_primary)->toBeFalse()
            ->and($guardian('mother')->phone)->toBe('+97577123456');

        $tashi = Student::query()->where('admission_no', 'A-002')->firstOrFail();
        expect($tashi->date_of_birth?->toDateString())->toBe('2014-02-14');
        expect(Enrolment::query()->where('student_id', $tashi->id)->sole()->class_id)->toBe($setup['six']->id);
        expect(GuardianStudent::query()->where('student_id', $tashi->id)->sole()->role)->toBe(GuardianRole::Guardian);
    });
});

it('normalizes header case and spacing', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $header = [' Admission No ', 'First Name', 'LAST_NAME', 'Class', ' section', 'Guardian1  Name', 'guardian1 relation'];
    $import = uploadImport($a, [['B-1', 'Pema', 'Dorji', 'V', 'A', 'Karma', 'Father']], $header);

    expect(importErrors($import))->toBe([])
        ->and($import->status)->toBe(StudentImportStatus::Validated)
        ->and($import->summary['students'] ?? null)->toBe(1);
});

it('reports a missing required column and an unknown column on the header row', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $import = uploadImport($a, [['B-1', 'Pema', 'V', 'A', 'Karma', 'Father', 'x']], ['admission_no', 'first_name', 'class', 'section', 'guardian1_name', 'guardian1_relation', 'nickname']);

    expect($import->status)->toBe(StudentImportStatus::Failed)
        ->and(importErrors($import))->toBe([1 => [
            __('people.import.error.missing_column', ['column' => 'last_name']),
            __('people.import.error.unknown_column', ['column' => 'G']),
        ]]);
});

it('skips blank trailing rows', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $blank = array_fill(0, count(ImportTemplate::COLUMNS), null);
    $spaces = array_fill(0, count(ImportTemplate::COLUMNS), '  ');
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
        $rows[] = importRow(['admission_no' => 1001 + $i, 'guardian1_phone' => $phone]);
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

it('reports a bad phone as a row error', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $import = uploadImport($a, [importRow(['guardian1_phone' => '1234']), importRow(['guardian2_name' => 'Sonam', 'guardian2_relation' => 'Mother', 'guardian2_email' => 'not-an-email'])]);

    expect(importErrors($import))->toBe([
        2 => [columnError('guardian1_phone', 'people.guardian.phone_invalid')],
        3 => [columnError('guardian2_email', 'people.guardian.email_invalid')],
    ]);
});

it('creates one guardian for siblings on different rows', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    // A guardian the school already has, by email: reused without asking (the import cannot confirm per row).
    $known = inSchool($a, fn () => Guardian::factory()->create(['name' => 'Sonam Choden', 'email' => 'sonam@example.com', 'phone' => null]));

    $import = uploadImport($a, [
        importRow(['guardian1_phone' => '17111111', 'guardian1_email' => 'karma@example.com', 'guardian2_name' => 'Sonam', 'guardian2_relation' => 'Mother', 'guardian2_email' => 'sonam@example.com']),
        // The sibling's father by phone only, then by email only.
        importRow(['guardian1_phone' => '+975 17111111']),
        importRow(['guardian1_email' => 'KARMA@example.com', 'guardian2_name' => 'Sonam', 'guardian2_relation' => 'Mother', 'guardian2_email' => 'sonam@example.com']),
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
        importRow(['guardian1_phone' => '17222222', 'guardian1_email' => 'other@example.com']),
        // One guardian, whose email differs from the one given.
        importRow(['guardian1_phone' => '17333333', 'guardian1_email' => 'new@example.com']),
        // Within the file: row 5 says the same phone as row 4 with another email.
        importRow(['guardian1_phone' => '17444444', 'guardian1_email' => 'four@example.com']),
        importRow(['guardian1_phone' => '17444444', 'guardian1_email' => 'five@example.com']),
    ]);

    $mismatch = columnError('guardian1_phone', 'people.guardian.contact_mismatch');
    expect(importErrors($import))->toBe([2 => [$mismatch], 3 => [$mismatch], 5 => [$mismatch]]);
});

it('maps guardian relations onto the fixed slots and refuses anything else', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $import = uploadImport($a, [
        importRow(['guardian1_relation' => ' FATHER ']),
        importRow(['guardian1_relation' => 'uncle']),
        importRow(['guardian1_relation' => '']),
        importRow(['guardian2_name' => 'Sonam', 'guardian2_relation' => 'father']),
        // The same person in two places on one row.
        importRow(['guardian1_phone' => '17555555', 'guardian2_name' => 'Sonam', 'guardian2_relation' => 'Mother', 'guardian2_phone' => '17555555']),
        // A second guardian's details without a name.
        importRow(['guardian2_phone' => '17666666']),
    ]);

    expect(importErrors($import))->toBe([
        3 => [__('people.import.error.relation_invalid', ['column' => 'guardian1_relation'])],
        4 => [__('people.import.error.required', ['column' => 'guardian1_relation'])],
        5 => [__('people.import.error.same_slot')],
        6 => [columnError('guardian2_phone', 'people.guardian.same_as_other_slot')],
        7 => [__('people.import.error.required', ['column' => 'guardian2_name']), __('people.import.error.required', ['column' => 'guardian2_relation'])],
    ]);
});

it('reports missing required fields', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $import = uploadImport($a, [importRow(['admission_no' => '', 'first_name' => ' ', 'last_name' => null, 'class' => '', 'section' => '', 'guardian1_name' => '', 'guardian1_relation' => '', 'gender' => 'male'])]);

    $required = fn (string $column): string => __('people.import.error.required', ['column' => $column]);
    expect(importErrors($import))->toBe([2 => [
        $required('admission_no'), $required('first_name'), $required('last_name'), $required('class'), $required('section'),
        $required('guardian1_name'), $required('guardian1_relation'),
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
        expect(Storage::disk('local')->exists(StartStudentImport::path($done)))->toBeFalse();
    }
});

it('shows row errors on the screen and the import button only when error-free', function (): void {
    [$a] = twoSchools();
    importSetup($a);
    ActsInSchool::setupAdmin($a);

    $upload = fn (string $path): UploadedFile => UploadedFile::fake()->createWithContent('students.xlsx', (string) file_get_contents($path));

    $screen = Livewire::test(ImportStudents::class);
    $screen->set('file', $upload(xlsxFile([importRow(['guardian1_phone' => '1234'])])));
    $screen->call('checkFile');
    $screen->assertSee(columnError('guardian1_phone', 'people.guardian.phone_invalid'));
    $screen->assertDontSee(trans_choice('people.import.commit', 1, ['count' => 1]));

    $failedId = $screen->get('importId');
    expect($failedId)->toBeString();

    // Fixed, uploaded again: a new import, error-free, with its summary and the button.
    $screen->set('file', $upload(xlsxFile([importRow(['admission_no' => 'S-1', 'guardian1_phone' => '17123456'])])));
    $screen->call('checkFile');
    $screen->assertDontSee(columnError('guardian1_phone', 'people.guardian.phone_invalid'));
    $screen->assertSee(trans_choice('people.import.commit', 1, ['count' => 1]));
    $screen->assertSee(__('people.import.summary', ['students' => 1, 'new' => 1, 'reused' => 0]));
    expect($screen->get('importId'))->not->toBe($failedId);

    // The button asks first; nothing is imported until confirmed.
    $screen->call('askCommit');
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
    $path = tempnam(sys_get_temp_dir(), 'template-').'.xlsx';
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
        'admission_no', 'first_name', 'last_name', 'date_of_birth', 'gender', 'cid', 'class', 'section',
        'guardian1_name', 'guardian1_relation', 'guardian1_email', 'guardian1_phone',
        'guardian2_name', 'guardian2_relation', 'guardian2_email', 'guardian2_phone',
    ]);
});

it('saves nothing until commit and refuses to commit with errors', function (): void {
    [$a] = twoSchools();
    importSetup($a);

    $clean = uploadImport($a, [importRow(['guardian1_phone' => '17123456'])]);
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
    commitImport($a, uploadImport($a, [importRow(['guardian1_email' => 'e@example.com', 'guardian1_phone' => '17900002'])]));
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
