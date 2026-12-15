<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ConfirmOpeningImport;
use App\Modules\Fees\Actions\RecordOpeningArrears;
use App\Modules\Fees\Actions\RecordOpeningCredit;
use App\Modules\Fees\Actions\RecordOpeningDeposit;
use App\Modules\Fees\Actions\StartOpeningImport;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\DepositKind;
use App\Modules\Fees\Import\OpeningSheetReader;
use App\Modules\Fees\Jobs\CommitOpeningImport;
use App\Modules\Fees\Jobs\ExpireOpeningImports;
use App\Modules\Fees\Jobs\ValidateOpeningImport;
use App\Modules\Fees\Livewire\OpeningBalances;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeOpeningImport;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\OpeningImportStatus;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\PeriodKind;
use App\Modules\Fees\Queries\DepositsHeld;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\PostingRefused;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Support\SecurityDepositsAccount;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\LockOrder;
use Tests\Support\Money\FeeDocumentChecks;
use Tests\Support\Periods as TestPeriods;
use Tests\Support\XlsxFormulas;

/*
 * The opening balances import (C15; Task 16's validate-then-commit): an .xlsx of admission_no, owed_amount,
 * original_due_on, credit_amount, not_billed. Validation saves only the import (its rows encrypted, its errors by
 * row); the commit, once confirmed, records every row in one transaction through RecordOpeningArrears and
 * RecordOpeningCredit, or nothing, then purges the rows. fees.setup.manage throughout.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    Storage::fake(FeeOpeningImport::UPLOAD_DISK);
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
    oiTempFiles();
});

/** A new temporary .xlsx path, removed after the test; with no argument, removes every one made so far. */
function oiTempFiles(bool $make = false): string
{
    /** @var list<string> $made */
    static $made = [];
    if (! $make) {
        foreach ($made as $file) {
            @unlink($file);
        }
        $made = [];

        return '';
    }
    $base = (string) tempnam(sys_get_temp_dir(), 'opening-test-');
    array_push($made, $base, $base.'.xlsx');

    return $base.'.xlsx';
}

/**
 * An .xlsx upload: the header, then each row's cells in the header's order.
 *
 * @param  list<array<string, string|int|float|null>>  $rows
 * @param  list<string>|null  $header
 * @param  list<int|float|string>  $formulaResults  what Excel saved as each formula cell's result (XlsxFormulas)
 */
function oiUpload(array $rows, ?array $header = null, array $formulaResults = []): UploadedFile
{
    $header ??= OpeningSheetReader::COLUMNS;
    $path = oiTempFiles(true);
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues($header));
    foreach ($rows as $row) {
        $writer->addRow(Row::fromValues(array_map(fn (string $column): string|int|float|null => $row[$column] ?? null, $header)));
    }
    $writer->close();
    if ($formulaResults !== []) {
        XlsxFormulas::cacheResults($path, $formulaResults);
    }

    return UploadedFile::fake()->createWithContent('opening.xlsx', (string) file_get_contents($path));
}

/**
 * Uploads $rows as the signed-in accountant and validates them (the jobs run inline on the sync queue).
 *
 * @param  list<array<string, string|int|float|null>>  $rows
 * @param  list<string>|null  $header
 */
function oiImport(array $rows, ?array $header = null): FeeOpeningImport
{
    return app(StartOpeningImport::class)->handle(oiUpload($rows, $header))->refresh();
}

function oiCommit(FeeOpeningImport $import): FeeOpeningImport
{
    app(ConfirmOpeningImport::class)->handle($import);

    return $import->refresh();
}

/** The import's rows as the table holds them (encrypted). */
function oiRawRows(FeeOpeningImport $import): string
{
    $raw = DB::table('fee_opening_imports')->where('id', $import->id)->value('rows');

    return is_string($raw) ? $raw : '';
}

function oiNo(Enrolment $enrolment): string
{
    return Student::query()->findOrFail($enrolment->student_id)->admission_no;
}

/**
 * FeePayments::school() with Karma and Sonam enrolled from March, nothing charged.
 *
 * @return array{school: School, section: Section, pema: Enrolment, karma: Enrolment, sonam: Enrolment}
 */
function oiSchool(): array
{
    ['school' => $school, 'section' => $section, 'pema' => $pema] = FeePayments::school();

    return ['school' => $school, 'section' => $section, 'pema' => $pema, 'karma' => FeeEnrolments::enrol($section, 'Karma'), 'sonam' => FeeEnrolments::enrol($section, 'Sonam')];
}

/** @return array<int, list<string>> */
function oiErrors(FeeOpeningImport $import): array
{
    $errors = [];
    foreach ($import->errors as $row => $messages) {
        $errors[(int) $row] = $messages;
    }
    ksort($errors);

    return $errors;
}

function oiError(string $column, string $key): string
{
    return __('fees.opening.import.error.invalid', ['column' => $column, 'message' => __($key)]);
}

it('the import validates before it commits', function (): void {
    ['karma' => $karma, 'sonam' => $sonam] = oiSchool();

    $import = oiImport([
        ['admission_no' => oiNo($karma), 'owed_amount' => '28,000.50', 'original_due_on' => '2026-01-10'],
        ['admission_no' => oiNo($sonam), 'credit_amount' => 6000],
    ]);

    // Validated: the counts and totals, nothing recorded, the rows held encrypted, the upload gone.
    expect($import->status)->toBe(OpeningImportStatus::Validated)
        ->and($import->errors)->toBe([])
        ->and($import->summary)->toEqual(['students' => 2, 'arrears' => 1, 'owed' => 2_800_050, 'credits' => 1, 'credit' => 600_000, 'deposits' => 0, 'deposit' => 0])
        ->and(FeeCharge::query()->where('source', ChargeSource::Opening)->count())->toBe(0)
        ->and(FeePayment::query()->where('method', PaymentMethod::Opening)->count())->toBe(0)
        ->and(str_contains(oiRawRows($import), oiNo($karma)))->toBeFalse()
        ->and(Storage::disk(FeeOpeningImport::UPLOAD_DISK)->exists($import->uploadPath()))->toBeFalse();

    $import = oiCommit($import);

    // Committed: each row recorded through its Action, the rows purged.
    $charge = FeeCharge::query()->where('source', ChargeSource::Opening)->sole();
    $credit = FeePayment::query()->where('method', PaymentMethod::Opening)->sole();
    expect($import->status)->toBe(OpeningImportStatus::Committed)
        ->and($import->rows)->toBeNull()
        ->and($import->committed_at)->not->toBeNull()
        ->and([$charge->student_id, $charge->amount->format(), $charge->issued_on->toDateString(), $charge->due_on->toDateString(), $charge->description])
        ->toBe([$karma->student_id, 'Nu. 28,000.50', '2026-03-01', '2026-01-10', __('fees.opening.import.description')])
        ->and([$credit->lines()->sole()->student_id, $credit->amount->format(), $credit->receipt_no, $credit->recorded_by_user_id])
        ->toBe([$sonam->student_id, 'Nu. 6,000.00', 'OPN-2026-000001', $import->uploaded_by_user_id]);

    // Confirmed again (another tab): refused, nothing more.
    expect(refusedWith(fn () => app(ConfirmOpeningImport::class)->handle($import)))->toBe('import|fees.opening.import.not_ready')
        ->and(FeeCharge::query()->where('source', ChargeSource::Opening)->count())->toBe(1);
});

it('reads 0 in the amount column not used as blank, of either kind (C16 review M10)', function (): void {
    ['karma' => $karma, 'sonam' => $sonam, 'pema' => $pema] = oiSchool();

    // An accountant's sheet holds zeros where the row has no amount of that kind: as a number, or as text.
    $import = oiImport([
        ['admission_no' => oiNo($karma), 'owed_amount' => 14000, 'original_due_on' => '2026-01-10', 'credit_amount' => 0],
        ['admission_no' => oiNo($sonam), 'owed_amount' => '0.00', 'credit_amount' => 2500],
        // Zero in both is still neither.
        ['admission_no' => oiNo($pema), 'owed_amount' => 0, 'credit_amount' => '0'],
    ]);

    expect(oiErrors($import))->toBe([4 => [__('fees.opening.import.error.neither')]]);

    $import = oiImport([
        ['admission_no' => oiNo($karma), 'owed_amount' => 14000, 'original_due_on' => '2026-01-10', 'credit_amount' => 0],
        ['admission_no' => oiNo($sonam), 'owed_amount' => '0.00', 'credit_amount' => 2500],
    ]);

    expect($import->status)->toBe(OpeningImportStatus::Validated)
        ->and($import->summary)->toEqual(['students' => 2, 'arrears' => 1, 'owed' => 1_400_000, 'credits' => 1, 'credit' => 250_000, 'deposits' => 0, 'deposit' => 0]);
});

it('reads a formula cell as the result Excel saved, not its formula (phase C review I4)', function (): void {
    ['karma' => $karma] = oiSchool();

    // The accountant's arrears built by formula: two months of tuition, due on a DATE() of 10 January 2026.
    $upload = oiUpload([['admission_no' => oiNo($karma), 'owed_amount' => '=14000*2', 'original_due_on' => '=DATE(2026,1,10)']], formulaResults: [28000, 46032]);
    $import = app(StartOpeningImport::class)->handle($upload)->refresh();

    expect($import->errors)->toBe([])
        ->and($import->summary)->toEqual(['students' => 1, 'arrears' => 1, 'owed' => 2_800_000, 'credits' => 0, 'credit' => 0, 'deposits' => 0, 'deposit' => 0]);
    oiCommit($import);
    expect(FeeCharge::query()->where('source', ChargeSource::Opening)->sole()->due_on->toDateString())->toBe('2026-01-10');
});

it('reports an unknown admission number as a row error and commits nothing', function (): void {
    ['karma' => $karma] = oiSchool();

    $import = oiImport([
        ['admission_no' => oiNo($karma), 'owed_amount' => 1000, 'original_due_on' => '2026-02-10'],
        ['admission_no' => 'NO-SUCH-1', 'owed_amount' => 500, 'original_due_on' => '2026-02-10'],
    ]);

    expect($import->status)->toBe(OpeningImportStatus::Failed)
        ->and(oiErrors($import))->toBe([3 => [oiError('admission_no', 'fees.opening.import.error.unknown_student')]])
        ->and($import->rows)->toBeNull()
        ->and(refusedWith(fn () => app(ConfirmOpeningImport::class)->handle($import)))->toBe('import|fees.opening.import.not_ready')
        ->and(FeeCharge::query()->where('source', ChargeSource::Opening)->count())->toBe(0);
});

it('finds every row\'s errors before anything is saved', function (): void {
    ['school' => $school, 'section' => $section, 'pema' => $pema, 'karma' => $karma, 'sonam' => $sonam] = oiSchool();
    app(RecordOpeningCredit::class)->handle($pema->student_id, Money::ngultrum(100));
    $orphan = Student::factory()->create(['first_name' => 'Tashi', 'last_name' => 'Wangmo']);

    $import = oiImport([
        ['admission_no' => oiNo($karma), 'owed_amount' => 1000, 'original_due_on' => '2026-02-10', 'credit_amount' => 50],
        ['admission_no' => oiNo($sonam)],
        ['admission_no' => oiNo($sonam), 'owed_amount' => '12.345', 'original_due_on' => '10 Feb'],
        ['admission_no' => '', 'credit_amount' => 10],
        ['admission_no' => $orphan->admission_no, 'credit_amount' => 10],
        ['admission_no' => oiNo($pema), 'credit_amount' => 10],
        ['admission_no' => oiNo($karma), 'owed_amount' => 10, 'not_billed' => 'perhaps'],
        ['admission_no' => oiNo($karma), 'credit_amount' => 10, 'not_billed' => 'yes'],
    ]);

    expect($import->status)->toBe(OpeningImportStatus::Failed)
        ->and(oiErrors($import))->toBe([
            2 => [__('fees.opening.import.error.both')],
            3 => [__('fees.opening.import.error.neither')],
            4 => [oiError('owed_amount', 'fees.opening.import.error.amount'), oiError('original_due_on', 'fees.opening.import.error.date'), __('fees.opening.import.error.repeated')],
            5 => [oiError('admission_no', 'fees.opening.import.error.required')],
            6 => [oiError('admission_no', 'fees.opening.no_enrolment')],
            7 => [oiError('admission_no', 'fees.opening.already_entered')],
            8 => [oiError('original_due_on', 'fees.opening.import.error.required'), oiError('not_billed', 'fees.opening.import.error.yes_no'), __('fees.opening.import.error.repeated')],
            9 => [oiError('not_billed', 'fees.opening.not_billed_active'), __('fees.opening.import.error.repeated')],
        ]);
});

it('refuses a sheet with a column missing or unknown, naming the column and never a cell', function (): void {
    oiSchool();

    $import = oiImport([['admission_no' => 'ADM-1', 'owed_amount' => 10]], ['admission_no', 'owed_amount', 'original_due_on', 'surprise']);

    expect($import->status)->toBe(OpeningImportStatus::Failed)
        ->and(oiErrors($import))->toBe([1 => [
            __('fees.opening.import.error.missing_column', ['column' => 'credit_amount']),
            __('fees.opening.import.error.unknown_column', ['column' => 'D']),
        ]]);
});

it('commits nothing when the switch-over month is closed before the commit', function (): void {
    ['karma' => $karma, 'sonam' => $sonam] = oiSchool();
    $import = oiImport([
        ['admission_no' => oiNo($sonam), 'credit_amount' => 600],
        ['admission_no' => oiNo($karma), 'owed_amount' => 1000, 'original_due_on' => '2026-02-10'],
    ]);
    TestPeriods::close(FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole());

    $import = oiCommit($import);

    expect($import->status)->toBe(OpeningImportStatus::Failed)
        ->and(oiErrors($import))->toBe([1 => [__('fees.opening.locked')]])
        ->and($import->rows)->toBeNull()
        ->and(FeeCharge::query()->where('source', ChargeSource::Opening)->count())->toBe(0)
        ->and(FeePayment::query()->where('method', PaymentMethod::Opening)->count())->toBe(0);
});

it('commits nothing when a row is refused at the commit, and names that row', function (): void {
    ['karma' => $karma, 'sonam' => $sonam] = oiSchool();
    $import = oiImport([
        ['admission_no' => oiNo($sonam), 'credit_amount' => 600],
        ['admission_no' => oiNo($karma), 'owed_amount' => 1000, 'original_due_on' => '2026-02-10'],
    ]);
    // Entered on the screen between the check and the commit.
    app(RecordOpeningArrears::class)->handle($karma->student_id, null, Money::ngultrum(5), CarbonImmutable::parse('2026-02-10'), 'Typed in');

    $import = oiCommit($import);

    expect($import->status)->toBe(OpeningImportStatus::Failed)
        ->and(oiErrors($import))->toBe([3 => [oiError('admission_no', 'fees.opening.already_entered')]])
        ->and(FeePayment::query()->where('method', PaymentMethod::Opening)->count())->toBe(0)
        ->and(FeeCharge::query()->where('source', ChargeSource::Opening)->count())->toBe(1);
});

it('marks a leaver\'s fee enrolment not billed from the sheet', function (): void {
    ['school' => $school, 'section' => $section] = oiSchool();
    $tashi = Student::factory()->create(['first_name' => 'Tashi', 'last_name' => 'Wangmo']);
    $enrolment = app(EnrolStudent::class)->handle($tashi, $section, CarbonImmutable::parse('2026-03-01'));
    $accountant = auth()->user() ?? throw new LogicException('No one is signed in.');
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::SchoolAdmin));
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-03-01'], $tashi);
    ActsInSchool::signedIn($school, $accountant);

    $import = oiCommit(oiImport([['admission_no' => $tashi->admission_no, 'owed_amount' => 900, 'original_due_on' => '2025-12-10', 'not_billed' => 'Yes']]));

    expect($import->status)->toBe(OpeningImportStatus::Committed)
        ->and(FeeEnrolment::query()->where('enrolment_id', $enrolment->id)->sole()->period_kind)->toBe(PeriodKind::NotBilled);
});

it('takes every row\'s student and fee enrolment locks before the month and the numbers', function (): void {
    ['karma' => $karma, 'sonam' => $sonam, 'pema' => $pema] = oiSchool();
    $import = oiImport([
        ['admission_no' => oiNo($karma), 'owed_amount' => 1000, 'original_due_on' => '2026-02-10'],
        ['admission_no' => oiNo($sonam), 'credit_amount' => 600],
        ['admission_no' => oiNo($pema), 'owed_amount' => 2000, 'original_due_on' => '2026-02-10'],
    ]);

    $students = [];
    DB::listen(function ($query) use (&$students): void {
        if (str_contains($query->sql, 'from "students"') && str_ends_with(trim($query->sql), 'for key share')) {
            $students[] = count($query->bindings);
        }
    });
    $locks = LockOrder::record(fn () => oiCommit($import));

    // The import row, then (design 5.5) every row's student at once, their enrolments, all their fee enrolments,
    // then the month: the first student lock takes all three, so no row's student or fee enrolment is first locked
    // after another row's month or numbers (each Action's own locks after it are of rows already held).
    expect(array_slice($locks, 0, 5))->toBe(['fee_opening_imports update', 'students key share', 'enrolments share', 'fee_enrolments update', 'fiscal_periods share'])
        ->and($students[0] ?? 0)->toBeGreaterThanOrEqual(3)
        ->and(FeeCharge::query()->where('source', ChargeSource::Opening)->count())->toBe(2);
});

it('commits as the uploader only while they may still set fees up', function (): void {
    ['school' => $school, 'karma' => $karma] = oiSchool();
    $import = oiImport([['admission_no' => oiNo($karma), 'owed_amount' => 1000, 'original_due_on' => '2026-02-10']]);
    // Uploaded, as the rows show, by someone who may no longer set fees up (their role changed since): the commit
    // resolves the uploader's access afresh, as a queued report run does.
    $facilitator = ActsInSchool::userWithRole($school, Role::Facilitator);
    $import->forceFill(['uploaded_by_user_id' => $facilitator->id])->save();
    app(ConfirmOpeningImport::class)->handle($import);

    expect($import->refresh()->status)->toBe(OpeningImportStatus::Failed)
        ->and(oiErrors($import))->toBe([1 => [__('fees.opening.import.error.not_allowed')]])
        ->and(FeeCharge::query()->where('source', ChargeSource::Opening)->count())->toBe(0);
});

it('needs fees.setup.manage to upload and to commit', function (): void {
    ['school' => $school, 'karma' => $karma] = oiSchool();
    $import = oiImport([['admission_no' => oiNo($karma), 'owed_amount' => 1000, 'original_due_on' => '2026-02-10']]);

    foreach ([Role::Facilitator, Role::Principal] as $role) {
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(fn () => app(StartOpeningImport::class)->handle(oiUpload([])))->toThrow(AuthorizationException::class)
            ->and(fn () => app(ConfirmOpeningImport::class)->handle($import))->toThrow(AuthorizationException::class);
    }
    ActsInSchool::asSupport($school);
    expect(fn () => app(ConfirmOpeningImport::class)->handle($import))->toThrow(AuthorizationException::class)
        ->and($import->refresh()->status)->toBe(OpeningImportStatus::Validated);
});

it('uploads, checks and imports from the screen', function (): void {
    ['karma' => $karma] = oiSchool();

    $page = Livewire::test(OpeningBalances::class)
        ->set('file', oiUpload([['admission_no' => oiNo($karma), 'owed_amount' => 1000, 'original_due_on' => '2026-02-10']]))
        ->call('checkFile');
    $page->assertHasNoErrors();
    $page->assertSee(__('fees.opening.import.ready'));
    $page->call('askCommit')->assertSet('confirming', true);
    $page->call('confirmImport');

    expect(FeeCharge::query()->where('source', ChargeSource::Opening)->sole()->student_id)->toBe($karma->student_id);
    $page->assertSee(trans_choice('fees.opening.import.committed', 1, ['count' => 1]));

    // The template is the six columns.
    Livewire::test(OpeningBalances::class)->call('downloadTemplate')->assertFileDownloaded('opening-balances-template.xlsx');
});

it('refuses an original due date before 2000 or after the switch-over date on its row (review M8)', function (): void {
    ['karma' => $karma, 'sonam' => $sonam] = oiSchool();

    $import = oiImport([
        ['admission_no' => oiNo($karma), 'owed_amount' => 100, 'original_due_on' => '0026-02-10'],
        ['admission_no' => oiNo($sonam), 'owed_amount' => 100, 'original_due_on' => '2026-03-02'],
    ]);

    expect(oiErrors($import))->toBe([
        2 => [oiError('original_due_on', 'fees.opening.due_on_out_of_range')],
        3 => [oiError('original_due_on', 'fees.opening.due_on_out_of_range')],
    ]);
});

it('says locked, not stopped, when the month is closed between the commit\'s check and its lock (review M1)', function (): void {
    ['karma' => $karma] = oiSchool();
    $import = oiImport([['admission_no' => oiNo($karma), 'owed_amount' => 1000, 'original_due_on' => '2026-02-10']]);
    // The books as a close that won the race between the two would leave them: open when asked, closed at the lock.
    $periods = app(Periods::class);
    app()->instance(Periods::class, new readonly class($periods) implements Periods
    {
        public function __construct(private Periods $periods) {}

        public function isOpen(CarbonImmutable $date): bool
        {
            return $this->periods->isOpen($date);
        }

        public function earliestOpenDate(): ?CarbonImmutable
        {
            return $this->periods->earliestOpenDate();
        }

        public function fiscalYearName(CarbonImmutable $date): string
        {
            return $this->periods->fiscalYearName($date);
        }

        public function fiscalYearRange(string $name): ?array
        {
            return $this->periods->fiscalYearRange($name);
        }

        public function lockOpen(CarbonImmutable $date): string
        {
            throw new PostingRefused('ledger.period_closed', 'entry_date');
        }

        // Only lockOpen() is forced: the real lockOpenOrToday() calls its own lockOpen(), not this one, so a path that
        // locks through lockOpenOrToday() is not refused by this double (Phase E3 re-review 5).
        public function lockOpenOrToday(CarbonImmutable $date, bool $postToday, string $dateField, string $closedKey, string $missingKey): array
        {
            return $this->periods->lockOpenOrToday($date, $postToday, $dateField, $closedKey, $missingKey);
        }

        public function lockReversalDay(CarbonImmutable $original): CarbonImmutable
        {
            return $this->periods->lockReversalDay($original);
        }

        public function reversalDay(CarbonImmutable $original): CarbonImmutable
        {
            return $this->periods->reversalDay($original);
        }
    });

    $import = oiCommit($import);

    expect($import->status)->toBe(OpeningImportStatus::Failed)
        ->and(oiErrors($import))->toBe([1 => [__('fees.opening.locked')]])
        ->and(FeeCharge::query()->where('source', ChargeSource::Opening)->count())->toBe(0);
});

it('expires an import not committed within 7 days, purging its rows and upload, and ends one a dead worker left (review I2)', function (): void {
    ['karma' => $karma, 'sonam' => $sonam] = oiSchool();
    $validated = oiImport([['admission_no' => oiNo($karma), 'owed_amount' => 1000, 'original_due_on' => '2026-02-10']]);
    $committed = oiCommit(oiImport([['admission_no' => oiNo($karma), 'owed_amount' => 1000, 'original_due_on' => '2026-02-10']]));
    $failed = FeeOpeningImport::factory()->create(['uploaded_by_user_id' => $validated->uploaded_by_user_id, 'status' => OpeningImportStatus::Failed, 'rows' => null, 'errors' => [2 => ['a row error']]]);
    $validating = FeeOpeningImport::factory()->create(['uploaded_by_user_id' => $validated->uploaded_by_user_id, 'status' => OpeningImportStatus::Validating, 'rows' => null]);
    Storage::disk(FeeOpeningImport::UPLOAD_DISK)->put($validating->uploadPath(), 'the upload');
    $committing = FeeOpeningImport::factory()->create(['uploaded_by_user_id' => $validated->uploaded_by_user_id, 'status' => OpeningImportStatus::Committing, 'rows' => [['row' => 2, 'fields' => ['admission_no' => 'X']]]]);

    // Eight days on, one more upload that is still fresh.
    Carbon::setTestNow('2026-11-23 10:00:00');
    $fresh = oiImport([['admission_no' => oiNo($sonam), 'owed_amount' => 5, 'original_due_on' => '2026-02-10']]);
    ExpireOpeningImports::dispatch();

    $state = fn (FeeOpeningImport $import): array => [$import->refresh()->status, $import->rows === null, $import->expired_at !== null];
    foreach ([$validated, $validating, $committing] as $import) {
        expect($state($import))->toBe([OpeningImportStatus::Failed, true, true])
            ->and(oiErrors($import))->toBe([1 => [__('fees.opening.import.error.expired')]])
            ->and(Storage::disk(FeeOpeningImport::UPLOAD_DISK)->exists($import->uploadPath()))->toBeFalse();
    }
    expect($state($committed))->toBe([OpeningImportStatus::Committed, true, false])
        ->and($state($failed))->toBe([OpeningImportStatus::Failed, true, false])
        ->and(oiErrors($failed))->toBe([2 => ['a row error']])
        ->and($state($fresh))->toBe([OpeningImportStatus::Validated, false, false])
        // An expired import can no longer be confirmed.
        ->and(refusedWith(fn () => app(ConfirmOpeningImport::class)->handle($validated)))->toBe('import|fees.opening.import.not_ready');
});

it('queues the expiry daily in every active school', function (): void {
    ['school' => $school] = oiSchool();
    $inactive = School::factory()->create(['is_active' => false]);
    Queue::fake();

    $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => $event->description === ExpireOpeningImports::SCHEDULE);
    expect($event)->toBeInstanceOf(Event::class);
    assert($event instanceof Event);
    expect($event->expression)->toBe('0 0 * * *');
    $event->run(app());

    $schools = [];
    foreach (Queue::pushed(ExpireOpeningImports::class) as $job) {
        assert($job instanceof ExpireOpeningImports);
        $schools[] = $job->schoolId;
    }
    expect(in_array($school->id, $schools, true))->toBeTrue()
        ->and(in_array($inactive->id, $schools, true))->toBeFalse();
    Queue::assertPushedOn(Queues::IMPORTS, ExpireOpeningImports::class);
});

it('commits from a worker with nobody signed in, as the uploader', function (): void {
    ['school' => $school, 'karma' => $karma, 'sonam' => $sonam] = oiSchool();
    $import = oiImport([
        ['admission_no' => oiNo($karma), 'owed_amount' => 1000, 'original_due_on' => '2026-02-10'],
        ['admission_no' => oiNo($sonam), 'credit_amount' => 600],
    ]);
    config(['queue.default' => 'database']);
    app(ConfirmOpeningImport::class)->handle($import);
    Auth::guard('web')->forgetUser();
    app()->forgetInstance(AccessContext::class);
    app(CurrentSchool::class)->clear();

    expect(Artisan::call('queue:work', ['connection' => 'database', '--queue' => Queues::IMPORTS, '--once' => true, '--tries' => 1]))->toBe(0);

    inSchool($school, function () use ($import, $sonam): void {
        $credit = FeePayment::query()->where('method', PaymentMethod::Opening)->sole();
        expect($import->refresh()->status)->toBe(OpeningImportStatus::Committed)
            ->and(FeeCharge::query()->where('source', ChargeSource::Opening)->count())->toBe(1)
            ->and([$credit->lines()->sole()->student_id, $credit->recorded_by_user_id])->toBe([$sonam->student_id, $import->uploaded_by_user_id]);
    });
});

it('commits 300 rows in one transaction, and says how long it took (review M6)', function (): void {
    ['section' => $section] = oiSchool();
    $rows = [];
    foreach (range(1, OpeningSheetReader::MAX_ROWS) as $n) {
        $student = Student::factory()->create(['first_name' => 'Row', 'last_name' => (string) $n]);
        app(EnrolStudent::class)->handle($student, $section, CarbonImmutable::parse('2026-03-01'));
        $rows[] = $n % 3 === 0 ? ['admission_no' => $student->admission_no, 'credit_amount' => $n] : ['admission_no' => $student->admission_no, 'owed_amount' => $n * 10, 'original_due_on' => '2026-02-10'];
    }
    $import = oiImport($rows);
    expect($import->status)->toBe(OpeningImportStatus::Validated);

    $started = microtime(true);
    $import = oiCommit($import);
    $seconds = microtime(true) - $started;
    fwrite(STDERR, sprintf("\nC15 M6: 300 opening rows committed in %.1f s\n", $seconds));

    expect($import->status)->toBe(OpeningImportStatus::Committed)
        ->and(FeeCharge::query()->where('source', ChargeSource::Opening)->count())->toBe(200)
        ->and(FeePayment::query()->where('method', PaymentMethod::Opening)->count())->toBe(100);
    // Within the job's timeout only when asked (MEASURE_OPENING_IMPORT=1): a wall-clock bound would fail on a slower
    // machine with no change to the code (re-review R2). The time is printed either way.
    if (getenv('MEASURE_OPENING_IMPORT') === '1') {
        expect($seconds)->toBeLessThan((float) CommitOpeningImport::TIMEOUT);
    }
});

it('marks an import failed when its job dies, deleting its upload, and leaves a finished one alone (F2 fix round 1, M8)', function (): void {
    ['school' => $school] = oiSchool();
    $disk = Storage::disk(FeeOpeningImport::UPLOAD_DISK);
    $validating = FeeOpeningImport::factory()->create(['status' => OpeningImportStatus::Validating, 'rows' => null]);
    $committing = FeeOpeningImport::factory()->create(['uploaded_by_user_id' => $validating->uploaded_by_user_id, 'status' => OpeningImportStatus::Committing, 'rows' => [['row' => 2, 'fields' => ['admission_no' => 'X']]]]);
    $committed = FeeOpeningImport::factory()->create(['uploaded_by_user_id' => $validating->uploaded_by_user_id, 'status' => OpeningImportStatus::Committed, 'rows' => null]);
    $disk->put($validating->uploadPath(), 'the upload');
    $jobs = [new ValidateOpeningImport($validating->id), new CommitOpeningImport($committing->id), new CommitOpeningImport($committed->id)];

    // As the worker calls it: outside the job's middleware, with no school current.
    app(CurrentSchool::class)->clear();
    foreach ($jobs as $job) {
        $job->failed(new RuntimeException('worker timed out'));
    }
    expect(app(CurrentSchool::class)->get())->toBeNull();
    app(CurrentSchool::class)->set($school);

    $stopped = [1 => [__('fees.opening.import.error.stopped')]];
    expect([$validating->refresh()->status, oiErrors($validating)])->toBe([OpeningImportStatus::Failed, $stopped])
        ->and([$committing->refresh()->status, oiErrors($committing)])->toBe([OpeningImportStatus::Failed, $stopped])
        ->and($committed->refresh()->status)->toBe(OpeningImportStatus::Committed)
        ->and($disk->exists($validating->uploadPath()))->toBeFalse();
});

it('refuses a workbook with a formula saved with no result, naming its cell (F2 fix round 1, I1)', function (): void {
    ['karma' => $karma] = oiSchool();
    // As openspout writes it: the formula with no result beside it (openspout would read it as 0).
    $import = app(StartOpeningImport::class)->handle(oiUpload([['admission_no' => oiNo($karma), 'owed_amount' => '=14000*2', 'original_due_on' => '2026-01-10']]))->refresh();

    expect($import->status)->toBe(OpeningImportStatus::Failed)
        ->and(oiErrors($import))->toBe([1 => [__('fees.opening.import.error.formula_unsaved', ['cell' => 'B2'])]]);
});

it('refuses a workbook with a formula whose saved result is empty, naming its cell (F2 fix round 2, I-A)', function (): void {
    ['karma' => $karma] = oiSchool();
    $path = oiTempFiles(true);
    $writer = new Writer;
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues(OpeningSheetReader::COLUMNS));
    $writer->addRow(Row::fromValues([oiNo($karma), '=14000*2', '2026-01-10', null, null]));
    $writer->close();
    XlsxFormulas::emptyResults($path);

    $import = app(StartOpeningImport::class)->handle(UploadedFile::fake()->createWithContent('opening.xlsx', (string) file_get_contents($path)))->refresh();
    expect($import->status)->toBe(OpeningImportStatus::Failed)
        ->and(oiErrors($import))->toBe([1 => [__('fees.opening.import.error.formula_unsaved', ['cell' => 'B2'])]]);
});

it('reads a text formula with a long result as its text (F2 fix round 3, I-C)', function (): void {
    ['karma' => $karma] = oiSchool();
    // The admission number after 70 spaces, as a formula's text result: read trimmed, as typed text is.
    $upload = oiUpload([['admission_no' => '=TRIM("x")', 'owed_amount' => 14000, 'original_due_on' => '2026-01-10']], formulaResults: [str_repeat(' ', 70).oiNo($karma)]);
    $import = app(StartOpeningImport::class)->handle($upload)->refresh();

    expect($import->errors)->toBe([])
        ->and($import->summary['students'] ?? null)->toBe(1);
});

it('imports a row with only a deposit, a row with arrears and a deposit, and refuses a row with owed and credit together as before', function (): void {
    ['karma' => $karma, 'sonam' => $sonam, 'pema' => $pema] = oiSchool();
    $rows = [
        ['admission_no' => oiNo($karma), 'deposit' => '12,500'],
        ['admission_no' => oiNo($sonam), 'owed_amount' => 28000, 'original_due_on' => '2026-01-10', 'deposit' => 10000],
        ['admission_no' => oiNo($pema), 'owed_amount' => 1000, 'original_due_on' => '2026-01-10', 'credit_amount' => 50, 'deposit' => 5000],
    ];

    // Owed and credit together are still refused, a deposit beside them or not; a deposit of nothing is no amount.
    $refused = oiImport($rows);
    expect(oiErrors($refused))->toBe([4 => [__('fees.opening.import.error.both')]])
        ->and(oiErrors(oiImport([['admission_no' => oiNo($pema), 'deposit' => '0']])))->toBe([2 => [__('fees.opening.import.error.neither')]])
        ->and(oiErrors(oiImport([['admission_no' => oiNo($pema), 'deposit' => '12.345']])))->toBe([2 => [oiError('deposit', 'fees.opening.import.error.amount')]]);

    $import = oiImport(array_slice($rows, 0, 2));
    expect($import->status)->toBe(OpeningImportStatus::Validated)
        ->and($import->summary)->toEqual(['students' => 2, 'arrears' => 1, 'owed' => 2_800_000, 'credits' => 0, 'credit' => 0, 'deposits' => 2, 'deposit' => 2_250_000]);

    $import = oiCommit($import);

    // Each row's arrears as today, and its deposit; the deposits numbered from the opening counter, the uploader's.
    $deposits = FeeDeposit::query()->orderBy('receipt_no')->get();
    expect($import->status)->toBe(OpeningImportStatus::Committed)
        ->and(FeeCharge::query()->where('source', ChargeSource::Opening)->sole()->only(['student_id']))->toBe(['student_id' => $sonam->student_id])
        ->and($deposits->map(fn (FeeDeposit $deposit): array => [$deposit->student_id, $deposit->kind, $deposit->amount->format(), $deposit->receipt_no, $deposit->recorded_by_user_id])->all())->toBe([
            [$karma->student_id, DepositKind::Opening, 'Nu. 12,500.00', 'OPN-2026-000001', $import->uploaded_by_user_id],
            [$sonam->student_id, DepositKind::Opening, 'Nu. 10,000.00', 'OPN-2026-000002', $import->uploaded_by_user_id],
        ])
        ->and(DepositsHeld::perStudent())->toEqual([$karma->student_id => Money::ngultrum(12_500), $sonam->student_id => Money::ngultrum(10_000)])
        ->and(FeeDocumentChecks::problems())->toBe([]);
});

it('refuses a row whose student already has an opening deposit, naming the column', function (): void {
    ['karma' => $karma, 'sonam' => $sonam, 'pema' => $pema] = oiSchool();
    app(RecordOpeningDeposit::class)->handle($karma->student_id, Money::ngultrum(12_500));
    // Arrears entered already do not stop a deposit on its own row; a deposit entered does not stop the arrears.
    app(RecordOpeningArrears::class)->handle($sonam->student_id, null, Money::ngultrum(500), CarbonImmutable::parse('2026-02-10'), 'Typed in');

    $import = oiImport([
        ['admission_no' => oiNo($karma), 'deposit' => 12500],
        ['admission_no' => oiNo($sonam), 'deposit' => 5000],
    ]);
    expect(oiErrors($import))->toBe([2 => [oiError('deposit', 'fees.deposit.opening.already_entered')]]);

    $import = oiCommit(oiImport([
        ['admission_no' => oiNo($karma), 'owed_amount' => 900, 'original_due_on' => '2026-02-10'],
        ['admission_no' => oiNo($sonam), 'deposit' => 5000],
    ]));
    expect($import->status)->toBe(OpeningImportStatus::Committed)
        ->and(FeeDeposit::query()->where('student_id', $sonam->student_id)->sole()->receipt_no)->toBe('OPN-2026-000002');

    // Entered on the screen between the check and the commit: the commit refuses the row on its deposit column.
    $import = oiImport([['admission_no' => oiNo($pema), 'credit_amount' => 100, 'deposit' => 7000]]);
    app(RecordOpeningDeposit::class)->handle($pema->student_id, Money::ngultrum(7_000));
    $import = oiCommit($import);
    expect($import->status)->toBe(OpeningImportStatus::Failed)
        ->and(oiErrors($import))->toBe([2 => [oiError('deposit', 'fees.deposit.opening.already_entered')]])
        ->and(FeePayment::query()->where('method', PaymentMethod::Opening)->count())->toBe(0);
});

it('takes the opening numbers before any journal number when a file has arrears and deposits but no credits', function (): void {
    ['karma' => $karma, 'sonam' => $sonam] = oiSchool();
    $import = oiImport([
        ['admission_no' => oiNo($karma), 'owed_amount' => 1000, 'original_due_on' => '2026-02-10'],
        ['admission_no' => oiNo($sonam), 'owed_amount' => 2000, 'original_due_on' => '2026-02-10', 'deposit' => 5000],
    ]);

    $counters = [];
    DB::listen(function ($query) use (&$counters): void {
        if (str_contains($query->sql, 'insert into document_counters') && is_string($query->bindings[2] ?? null)) {
            $counters[] = $query->bindings[2];
        }
    });
    $import = oiCommit($import);

    // Counter order (design 5.5): the opening counter is first taken before the journal's, never after it.
    expect($import->status)->toBe(OpeningImportStatus::Committed)
        ->and(array_values(array_unique($counters)))->toBe(['opening', 'journal'])
        ->and(FeeDeposit::query()->sole()->receipt_no)->toBe('OPN-2026-000001');
});

it('marks a leaver not billed from a row with only a deposit, and once from a row with arrears and a deposit (R104)', function (): void {
    ['school' => $school, 'section' => $section] = oiSchool();
    $accountant = auth()->user() ?? throw new LogicException('No one is signed in.');
    $leavers = [];
    foreach (['Tashi', 'Dawa'] as $name) {
        $student = Student::factory()->create(['first_name' => $name, 'last_name' => 'Wangmo']);
        $leavers[] = app(EnrolStudent::class)->handle($student, $section, CarbonImmutable::parse('2026-03-01'));
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::SchoolAdmin));
        app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-03-01'], $student);
        ActsInSchool::signedIn($school, $accountant);
    }
    [$onlyDeposit, $both] = $leavers;

    $import = oiCommit(oiImport([
        ['admission_no' => oiNo($onlyDeposit), 'deposit' => 12500, 'not_billed' => 'Yes'],
        ['admission_no' => oiNo($both), 'owed_amount' => 900, 'original_due_on' => '2026-02-10', 'deposit' => 5000, 'not_billed' => 'Yes'],
    ]));

    expect($import->status)->toBe(OpeningImportStatus::Committed);
    foreach ($leavers as $leaver) {
        expect(FeeEnrolment::query()->where('enrolment_id', $leaver->id)->sole()->period_kind)->toBe(PeriodKind::NotBilled);
    }
    // The row with both is marked by its first write (its deposit) only: the arrears after it carry no mark of their own.
    $deposit = FeeDeposit::query()->where('student_id', $both->student_id)->sole();
    $charge = FeeCharge::query()->where('student_id', $both->student_id)->sole();
    expect(AuditEvent::query()->where('action', RecordOpeningDeposit::AUDIT)->where('subject_id', $deposit->id)->sole()->after)->toMatchArray(['not_billed' => true])
        ->and(AuditEvent::query()->where('action', RecordOpeningArrears::AUDIT)->where('subject_id', $charge->id)->sole()->after)->toMatchArray(['not_billed' => false]);
});

it('refuses a deposit column while the school has no fees.deposit mapping, and a deposit below nothing', function (): void {
    ['karma' => $karma, 'sonam' => $sonam] = oiSchool();

    expect(oiErrors(oiImport([['admission_no' => oiNo($karma), 'deposit' => '-500']])))->toBe([2 => [oiError('deposit', 'fees.opening.import.error.amount')]]);

    AccountMapping::query()->where('mapping_key', SecurityDepositsAccount::HELD)->sole()->delete();
    $import = oiImport([
        ['admission_no' => oiNo($karma), 'deposit' => 12500],
        ['admission_no' => oiNo($sonam), 'credit_amount' => 100],
    ]);
    expect(oiErrors($import))->toBe([2 => [oiError('deposit', 'fees.deposit.not_set_up')]])
        ->and($import->status)->not->toBe(OpeningImportStatus::Validated);
});
