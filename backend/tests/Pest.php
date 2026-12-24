<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ApplyChartTemplate;
use App\Modules\Ledger\Actions\CompleteBooksSetup;
use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\People\Actions\SaveGuardian;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\Authorization\HealthAccess;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Database\ConstraintMode;
use App\Platform\Database\Transactions;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\Models\SchoolLogin;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use App\Platform\Identity\Sms\SmsSender;
use App\Platform\Identity\SubjectKind;
use App\Platform\Notifications\Push\PushTransport;
use App\Platform\Support\Models\SupportGrant;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\MessageBag;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Livewire\LivewireManager;
use Pest\TestSuite;
use Tests\Support\ActsInSchool;
use Tests\Support\FakePushTransport;
use Tests\Support\FakeSmsSender;
use Tests\Support\Fixtures;
use Tests\Support\LedgerChart;
use Tests\Support\Money\ChecksBooksAfterEach;
use Tests\Support\SourceFile;
use Tests\Support\Website;
use Tests\TestCase;

// Parallel database setup is done by Tests\Support\ParallelDatabase (clones of the
// migrated sms_test), not by Laravel's built-in handling, which cannot create databases as sms_app.
$_SERVER['LARAVEL_PARALLEL_TESTING_WITHOUT_DATABASES'] = '1';

// The schema is migrated once per run by `composer test` (see composer.json), so
// tests wrap themselves in a transaction instead of refreshing the database.
pest()->extend(TestCase::class)
    ->use(DatabaseTransactions::class)
    ->in('Platform', 'Modules', 'Feature', 'Unit', 'GuardRails');

// Guards that need (or refuse) the caller's own transaction count from the wrapper's level.
pest()->beforeEach(function (): void {
    // The parsed source the guard rails read is kept for one test file at a time (SourceFile::keepFor).
    SourceFile::keepFor((TestSuite::getInstance()->test ?? throw new LogicException('No test is running.'))::class);
    Transactions::useTestBaseline(DB::transactionLevel());
    // Stored files (Platform\Files) go to a fresh fake of their disk in every test, never to the real one.
    Storage::fake(config()->string('files.disk'));
    // And the website photos' public copies (Platform\Files\PublicImages) to a fresh fake of the public disk.
    Storage::fake(config()->string('files.public_disk'));
})->in('Platform', 'Modules', 'Feature', 'Unit', 'GuardRails');

// Push goes to a fresh recorder in every test (phpunit.xml sets PUSH_DRIVER=fake): fakePush() reads it.
pest()->beforeEach(function (): void {
    if (config('push.driver') === 'fake') {
        $fake = new FakePushTransport;
        app()->instance(FakePushTransport::class, $fake);
        app()->instance(PushTransport::class, $fake);
    }
})->in('Platform', 'Modules', 'Feature', 'Unit', 'GuardRails');

// Canary fixtures (routes, modules) are switched on per test by Tests\Support\Fixtures::enable().
pest()->afterEach(function (): void {
    Fixtures::disable();
})->in('GuardRails', 'Platform', 'Modules');

// The deferred checks, then ledger:verify in every school the test set, after every test that reaches documents
// (design 10.2), before the wrapping transaction rolls back: a posting test is checked wherever it is placed. Not the
// guard rails, which make one factory row of every model (a journal with no lines), never a whole document.
pest()->beforeEach(function (): void {
    ChecksBooksAfterEach::beforeTest();
})->afterEach(function (): void {
    $test = TestSuite::getInstance()->test;
    if ($test instanceof TestCase) {
        ChecksBooksAfterEach::afterTest($test);
    }
})->in('Modules', 'Platform', 'Feature');

/** The address of $path of $school's public site in $mode (`host` or `slug`): Tests\Support\Website::url. */
function siteUrl(School $school, string $mode, string $path): string
{
    return Website::url($school, $mode, $path);
}

/** The `app.school_id` setting of the default database connection ('' when cleared or never set). */
function dbSchoolSetting(): string
{
    $value = DB::scalar("select current_setting('app.school_id', true)");

    return is_string($value) ? $value : '';
}

/**
 * Two persisted schools.
 *
 * @return array{0: School, 1: School}
 */
function twoSchools(): array
{
    return [School::factory()->create(), School::factory()->create()];
}

/**
 * Two schools made quietly, without the five built-in roles every new school is given (BuiltInRoles), so a test or
 * a count in either sees only the rows it writes. A StaffRole made in one needs BuiltInRoles::seed() there first.
 *
 * @return array{School, School}
 */
function quietSchools(): array
{
    return [School::factory()->createQuietly(), School::factory()->createQuietly()];
}

/**
 * Raw query helpers, typed so tests can assert on catalogue rows.
 *
 * @param  list<mixed>  $bindings
 * @return list<array<string, mixed>>
 */
function dbRows(string $sql, array $bindings = []): array
{
    $rows = [];

    foreach (DB::select($sql, $bindings) as $row) {
        $columns = [];

        foreach (is_object($row) ? get_object_vars($row) : [] as $name => $value) {
            $columns[(string) $name] = $value;
        }

        $rows[] = $columns;
    }

    return $rows;
}

/**
 * @param  list<mixed>  $bindings
 * @return array<string, mixed>
 */
function dbRow(string $sql, array $bindings = []): array
{
    return dbRows($sql, $bindings)[0] ?? [];
}

/**
 * The first column of every row, as strings.
 *
 * @param  list<mixed>  $bindings
 * @return list<string>
 */
function dbStrings(string $sql, array $bindings = []): array
{
    return array_map(
        fn (array $row): string => is_string($value = reset($row)) ? $value : (string) json_encode($value),
        dbRows($sql, $bindings),
    );
}

/**
 * Runs a write the database must refuse, in its own transaction (a savepoint under the test's), and asserts which
 * constraint, index or trigger refused it: a test that expects any QueryException also passes on a typo in its
 * own SQL, or when a neighbouring constraint fires instead of the one it names.
 *
 * $atCommit is for a deferred constraint trigger. The test's wrapping transaction never commits, so the checks
 * waiting for the commit are run where the write's own transaction would have ended.
 */
function expectViolation(Closure $write, string $constraint, bool $atCommit = false): void
{
    $thrown = null;

    try {
        DB::transaction(function () use ($write, $atCommit): void {
            $write();

            if ($atCommit) {
                runDeferredChecks();
            }
        });
    } catch (QueryException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull("Nothing refused the write; expected {$constraint}.")
        ->and($thrown === null ? null : Violation::constraint($thrown))->toBe($constraint);
}

/**
 * Runs, now, the deferred constraint checks a commit would run (the test's wrapping transaction never commits),
 * and leaves later ones deferred again. A failing check throws its QueryException; PostgreSQL then leaves the
 * mode as it was (deferred).
 */
function runDeferredChecks(): void
{
    ConstraintMode::checkAll();
}

/** Switches SMS on (`sms.enabled`, off by default) with a recorder for its gateway. */
function fakeSmsInstall(): FakeSmsSender
{
    config(['sms.enabled' => true]);
    $fake = new FakeSmsSender;
    app()->instance(FakeSmsSender::class, $fake);
    app()->instance(SmsSender::class, $fake);

    return $fake;
}

/** The recorder installed by fakeSmsInstall(). */
function fakeSms(): FakeSmsSender
{
    return app(FakeSmsSender::class);
}

/** A parsed email or phone; throws on junk so a typo in a test fails loudly. */
function identifierOf(string $raw): Identifier
{
    return Identifier::parse($raw) ?? throw new RuntimeException("Not an identifier: {$raw}");
}

/**
 * Run a callback as a school, outside any school the test had set, and restore it afterwards.
 *
 * @template TReturn
 *
 * @param  callable(): TReturn  $callback
 * @return TReturn
 */
function inSchool(School $school, callable $callback): mixed
{
    return app(CurrentSchool::class)->run($school, fn () => $callback());
}

/**
 * The school_logins rows school sees, as [user_id, subject_kind, subject_id, matched_on], sorted.
 *
 * @return list<array{user_id: string, kind: string, subject_id: string, matched_on: string}>
 */
function bindingsIn(School $school): array
{
    return inSchool($school, function (): array {
        $rows = [];

        foreach (dbRows('select user_id, subject_kind, coalesce(staff_id, guardian_id, student_id) as subject_id, matched_on from school_logins order by user_id, subject_kind, subject_id') as $row) {
            $rows[] = [
                'user_id' => is_string($row['user_id']) ? $row['user_id'] : '',
                'kind' => is_string($row['subject_kind']) ? $row['subject_kind'] : '',
                'subject_id' => is_string($row['subject_id']) ? $row['subject_id'] : '',
                'matched_on' => is_string($row['matched_on']) ? $row['matched_on'] : '',
            ];
        }

        return $rows;
    });
}

/**
 * Full API sign-in (request-code, then verify-code with the fixed test code) and the new token.
 * Callers fix the code first: app(LoginCodeService::class)->generateCodeUsing(fn () => '123456').
 */
function apiSignIn(string $identifier, string $deviceId, string $deviceName = 'Test phone'): string
{
    http()->postJson('/api/v1/auth/request-code', ['identifier' => $identifier])->assertStatus(202);

    $token = http()->postJson('/api/v1/auth/verify-code', [
        'identifier' => $identifier, 'code' => '123456', 'device_id' => $deviceId, 'device_name' => $deviceName,
    ])->assertOk()->json('token');

    return is_string($token) ? $token : throw new RuntimeException('verify-code returned no token');
}

/**
 * A Livewire test component's error bag (Testable::errors() declares no return type).
 *
 * @param  Testable<covariant Component>  $component
 */
function livewireErrors(Testable $component): MessageBag
{
    $errors = $component->errors();

    return $errors instanceof MessageBag ? $errors : throw new LogicException('The component has no error bag.');
}

/**
 * Livewire::test() with cookies on its requests (LivewireManager::withCookies() declares no return type).
 *
 * @param  array<string, string>  $cookies
 * @param  class-string<Component>  $component
 * @return Testable<Component>
 */
function livewireWithCookies(array $cookies, string $component): Testable
{
    $manager = Livewire::withCookies($cookies);

    return $manager instanceof LivewireManager ? $manager->test($component) : throw new LogicException('Not the Livewire manager.');
}

/** The running test case, typed, for HTTP calls (`$this` in a Pest closure is not typed as the TestCase). */
function http(): TestCase
{
    $test = TestSuite::getInstance()->test;

    return $test instanceof TestCase ? $test : throw new LogicException('http() is only available inside a running test.');
}

/**
 * The "field|message key" an Action refused with, or null when it went through. The message key must have a
 * translation.
 *
 * @param  Closure(): mixed  $action
 */
function refusedWith(Closure $action): ?string
{
    try {
        $action();
    } catch (FieldError $e) {
        expect(__($e->messageKey))->not->toBe($e->messageKey);

        return $e->field.'|'.$e->messageKey;
    }

    return null;
}

/** The translated message $action is refused with (a FieldError's, with its figures filled in), or null. */
function refusalMessage(Closure $action): ?string
{
    try {
        $action();
    } catch (FieldError $e) {
        return $e->message();
    }

    return null;
}

// --- Shared helpers of the People and audit tests (here, so a focused run of one file finds them) ---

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

/**
 * A subject's audit events, oldest first.
 *
 * @return list<AuditEvent>
 */
function auditTrail(string $subjectId): array
{
    return array_values(AuditEvent::query()->where('subject_id', $subjectId)->orderBy('occurred_at')->orderBy('id')->get()->all());
}

/**
 * The audit rows about $subjectId as text (action, then before and after as JSON).
 *
 * @return list<string>
 */
function auditTextIn(School $school, string $subjectId): array
{
    return array_map(fn (AuditEvent $event): string => $event->action.' '.json_encode([$event->before, $event->after]), inSchool($school, fn (): array => auditTrail($subjectId)));
}

/**
 * The SQL of every row-locking select $callback runs, in order.
 *
 * @return list<string>
 */
function lockingSelects(Closure $callback): array
{
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (str_contains($query->sql, 'for update') || str_contains($query->sql, 'for no key update')) {
            $locks[] = $query->sql;
        }
    });

    $callback();

    return $locks;
}

// --- Shared fixtures of the student tests (in the current school) ---

/**
 * The 2026 year (current, 1 Mar to 15 Dec unless other dates are given) and class V (position 7).
 *
 * @return array{year: AcademicYear, five: SchoolClass}
 */
function yearAndClassV(string $startsOn = '2026-03-01', string $endsOn = '2026-12-15'): array
{
    return [
        'year' => AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => $startsOn, 'ends_on' => $endsOn]),
        'five' => SchoolClass::factory()->create(['name' => 'V', 'position' => 7]),
    ];
}

/** A section of $class in $year. */
function sectionIn(AcademicYear $year, SchoolClass $class, string $name): Section
{
    return Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $class->id, 'name' => $name]);
}

// --- Shared fixtures of the ledger tests ---

/**
 * The current school, with the standard chart and its 2027 books, switched over on 1 January 2027 (the Poster
 * refuses any date before it, and every date before setup); returns January and February 2027.
 *
 * @return array{FiscalPeriod, FiscalPeriod}
 */
function booksOf(School $school): array
{
    ActsInSchool::as($school);
    app(ApplyChartTemplate::class)->handle();
    app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2027-01-01'));
    LedgerChart::switchOverOn('2027-01-01');

    return [
        FiscalPeriod::query()->where('starts_on', '2027-01-01')->firstOrFail(),
        FiscalPeriod::query()->where('starts_on', '2027-02-01')->firstOrFail(),
    ];
}

/**
 * $school with Books setup complete as its accountant would finish it (financial year from 1 January 2026, switched
 * over on 1 November 2026, the ledger on), with that accountant signed in; for the fees tests. Needs a test clock in
 * November 2026 (the switch-over date is bounded by today).
 */
function feesBooksOf(School $school): User
{
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    ActsInSchool::signedIn($school, $accountant);
    app(CompleteBooksSetup::class)->handle(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-11-01'), ['Bank of Bhutan']);

    return $accountant;
}

/**
 * Runs $callback on the owner connection, in a transaction of its own that is rolled back: with $triggers
 * switched off there, the owner can write what the triggers refuse to anyone.
 *
 * @param  list<array{string, string}>  $triggers  [table, trigger]
 */
function asOwnerPastTriggers(array $triggers, Closure $callback): void
{
    $owner = DB::connection('pgsql_owner');
    $default = DB::getDefaultConnection();
    $owner->beginTransaction();
    DB::setDefaultConnection('pgsql_owner');
    Transactions::useTestBaseline(DB::transactionLevel());

    try {
        $callback(fn () => array_map(fn (array $trigger): bool => $owner->statement("alter table {$trigger[0]} disable trigger {$trigger[1]}"), $triggers));
    } finally {
        app(CurrentSchool::class)->clear();
        DB::setDefaultConnection($default);
        $owner->rollBack();
        Transactions::useTestBaseline(DB::transactionLevel());
    }
}

// --- Shared helpers of the screen tests ---

/** How many times $student's health answers were read (HealthAccess::VIEWED). */
function healthViews(School $school, Student $student): int
{
    return count(array_filter(auditTextIn($school, $student->id), fn (string $row): bool => str_starts_with($row, HealthAccess::VIEWED.' ')));
}

/**
 * A rendered page or a Livewire update with what differs between two people taken out: their record id, name and
 * email, and the per-request values (component ids, checksums, the CSRF token).
 *
 * @param  array<string, string>  $replace
 */
function normalisedPage(string $content, array $replace): string
{
    $content = str_replace(array_keys($replace), array_values($replace), $content);

    return (string) preg_replace([
        '/wire:id=\\\\?"[^"\\\\]+\\\\?"/',
        '/(&quot;|\\\\?")checksum(&quot;|\\\\?"):(&quot;|\\\\?")[0-9a-f]+/',
        '/(&quot;|\\\\?")id(&quot;|\\\\?"):(&quot;|\\\\?")[A-Za-z0-9]+/',
        '/name="_token" value="[^"]+"/',
        '/<meta name="csrf-token" content="[^"]+"/',
        '/data-csrf="[^"]+"/',
    ], ['wire:id=X', 'checksum:X', 'id:X', '_token', 'csrf', 'data-csrf'], $content);
}

/** The table row of one staff member on the staff list page. */
function tableRowOf(string $page, string $id): string
{
    $start = strpos($page, '<tr wire:key="row-'.$id.'"');
    $end = $start === false ? false : strpos($page, '</tr>', $start);

    return $start === false || $end === false ? '' : substr($page, $start, $end - $start);
}

/**
 * A racing enrolment (fix N3): the next enrolment created in $section's year is preceded, in the same
 * transaction, by one for $student in that year, as if another save had committed it between the run's read and
 * its insert. Once.
 */
function raceEnrolmentInto(Section $section, Student $student): void
{
    $raced = false;
    Enrolment::creating(function (Enrolment $enrolment) use ($section, $student, &$raced): void {
        if ($raced || $enrolment->academic_year_id !== $section->academic_year_id) {
            return;
        }

        $raced = true;
        Enrolment::query()->create([
            'student_id' => $student->id,
            'academic_year_id' => $section->academic_year_id,
            'class_id' => $section->class_id,
            'status' => EnrolmentStatus::Active,
            'joined_on' => $section->academicYear()->firstOrFail()->starts_on->toDateString(),
        ]);
    });
}

// --- Shared helpers of the owner and support tests ---

/** A platform owner; with $email, that email is a verified identifier of theirs (they sign in, a record binds). */
function platformOwner(?string $email = null): User
{
    $owner = User::factory()->platformOwner()->create();

    if ($email !== null) {
        UserIdentifier::query()->create(['user_id' => $owner->id, 'type' => 'email', 'value' => $email, 'verified_at' => now()]);
    }

    return $owner;
}

/**
 * A support grant in $school, active unless the attributes say otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function grantSupport(School $school, array $attributes = []): SupportGrant
{
    return inSchool($school, fn (): SupportGrant => SupportGrant::factory()->create($attributes));
}

/**
 * What SchoolAccess gives $user in $school.
 *
 * @return list<Role>
 */
function rolesOf(User $user, School $school): array
{
    return inSchool($school, fn (): array => app(SchoolAccess::class)->resolve($user, $school)->roles);
}

/**
 * The school's support.request audit events, oldest first.
 *
 * @return list<AuditEvent>
 */
function supportRequests(School $school): array
{
    return inSchool($school, fn (): array => array_values(AuditEvent::query()->where('action', 'support.request')->orderBy('occurred_at')->orderBy('id')->get()->all()));
}

// --- Shared helper of the API tests ---

/**
 * The objects of an API list (a response's `json('data')`), keyed by their $key field. Anything that is not an
 * object with a string $key is dropped.
 *
 * @return array<string, array<string, mixed>>
 */
function apiRowsBy(mixed $rows, string $key = 'id'): array
{
    $byKey = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        $id = is_array($row) ? ($row[$key] ?? null) : null;
        if (is_array($row) && is_string($id)) {
            $byKey[$id] = array_filter($row, 'is_string', ARRAY_FILTER_USE_KEY);
        }
    }

    return $byKey;
}

// --- Shared helpers of the notification tests ---

/** The push recorder of this test (PUSH_DRIVER=fake). */
function fakePush(): FakePushTransport
{
    return app(FakePushTransport::class);
}

/** Binds a login ($user, or a new one) to the $kind record $recordId in the current school; returns the user. */
function bindLogin(SubjectKind $kind, string $recordId, ?User $user = null): User
{
    $user ??= User::factory()->create();

    SchoolLogin::factory()->create([
        'user_id' => $user->id,
        'subject_kind' => $kind,
        'staff_id' => $kind === SubjectKind::Staff ? $recordId : null,
        'guardian_id' => $kind === SubjectKind::Guardian ? $recordId : null,
        'student_id' => $kind === SubjectKind::Student ? $recordId : null,
    ]);

    return $user;
}

/**
 * Points push.fcm at a throwaway service account (a fresh RSA key, never a real credential) of project
 * `hillview-push`; returns the public key, PEM, to check a signature with.
 */
function useFcmTestCredentials(): string
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if ($key === false || ! openssl_pkey_export($key, $private)) {
        throw new RuntimeException('Could not make a test RSA key.');
    }

    config(['push.fcm' => [
        'project_id' => 'hillview-push',
        'credentials' => (string) json_encode([
            'type' => 'service_account',
            'client_email' => 'push@hillview-push.iam.gserviceaccount.com',
            'private_key' => $private,
        ]),
    ]]);

    $details = openssl_pkey_get_details($key);

    return is_array($details) && is_string($details['key'] ?? null) ? $details['key'] : throw new RuntimeException('No public key.');
}
