<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Process;
use Pest\Mutate\Support\Configuration\CliConfiguration;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\CiWorkflow;
use Tests\Support\MutationScope;

it('keeps at least the scope the plan has reached', function (): void {
    // A ratchet: later tasks add their namespaces (B4, B5, C5a, C7a, C16), and none is taken out again.
    expect(MutationScope::NAMESPACES)->toContain('App\Platform\Money')
        // C16: the whole of the fees arithmetic and the fee posting recipes (design 10.3), every mutant killed.
        ->and(MutationScope::NAMESPACES)->toContain('App\Modules\Fees\Calculation', 'App\Modules\Fees\Posting')
        // Website W3: the safe text format, what public pages show of staff's text.
        ->and(MutationScope::NAMESPACES)->toContain('App\Modules\Website\Text')
        // School roles phase end: the classes that decide who may do what, every mutant killed (the rest of
        // Platform\Authorization is screens, models and plumbing, covered by the suite, not mutated).
        ->and(MutationScope::FILES)->toContain(
            'app/Platform/Authorization/AccessContext.php',
            'app/Platform/Authorization/RoleRules.php',
            'app/Platform/Authorization/SchoolAccess.php',
            'app/Platform/Authorization/SyncRolePermissions.php',
        )
        // Website follow-ups (M8): how a phone number is read, and the one write a website visitor can make.
        ->and(MutationScope::FILES)->toContain('app/Platform/Identity/Phone.php', 'app/Modules/Website/Actions/ReceiveMessage.php')
        // Stage 2 Part 1 Phase A fix wave: the idempotent middleware, the push transport and the push token register.
        ->and(MutationScope::NAMESPACES)->toContain('App\Platform\Http\Idempotency', 'App\Platform\Notifications\Push')
        ->and(MutationScope::FILES)->toContain('app/Platform/Notifications/PushTokens.php')
        // Stage 2 Part 1 Phase B+C mutation wave: offline sync, the leave and month Actions, the absence alert, discipline.
        ->and(MutationScope::NAMESPACES)->toContain(
            'App\Modules\Attendance\Sync',
            'App\Modules\Attendance\Actions',
            'App\Modules\Attendance\Listeners',
            'App\Modules\Attendance\Jobs',
            'App\Modules\Discipline\Actions',
        )
        // Stage 2 Part 2 Phase P fix wave: the staff record's private details and the end-date reminder.
        ->and(MutationScope::FILES)->toContain(
            'app/Modules/People/Actions/AddStaffDocument.php',
            'app/Modules/People/Actions/ChangeStaffBankAccount.php',
            'app/Modules/People/Actions/ChangeStaffPosition.php',
            'app/Modules/People/Actions/DownloadStaffDocument.php',
            'app/Modules/People/Actions/SaveStaff.php',
            'app/Modules/People/Actions/VoidStaffDocument.php',
            'app/Modules/People/Jobs/RemindStaffEndDates.php',
            'app/Modules/People/Queries/StaffEndReminders.php',
        )
        // Stage 2 part 2 L1: the leave year, leave days and the starting leave types.
        ->and(MutationScope::NAMESPACES)->toContain('App\Modules\Leave\Support')
        // Stage 2 part 2 L2: the leave ledger's writer and the yearly opening.
        ->and(MutationScope::NAMESPACES)->toContain('App\Modules\Leave\Ledger')
        // Stage 2 part 2 Phase L fix wave (review I2): the leave Actions and queries that guard the balance, the daily
        // opening job and the ledger line model.
        ->and(MutationScope::NAMESPACES)->toContain('App\Modules\Leave\Actions', 'App\Modules\Leave\Queries')
        ->and(MutationScope::FILES)->toContain('app/Modules/Leave/Jobs/OpenLeaveYears.php', 'app/Modules/Leave/Models/LeaveLedgerLine.php')
        // Owner decisions D27 and D30 (review M6): the return lapse's listener and the restore that raises it.
        ->and(MutationScope::NAMESPACES)->toContain('App\Modules\Leave\Listeners')
        ->and(MutationScope::FILES)->toContain('app/Modules/People/Actions/RestoreStaff.php')
        // Stage 2 part 2 landing: the roll-call taker (who answers a child's leave) and the child leave queue.
        ->and(MutationScope::FILES)->toContain('app/Modules/Attendance/Queries/RollCallTaker.php', 'app/Modules/Attendance/Queries/ChildLeaveQueue.php')
        // Stage 2 Part 3 Phase F: the payment proof Actions and rules (F5, and the fix wave's review minors 3 and 4),
        // what a parent may see of another family, and the overdue reminders.
        ->and(MutationScope::FILES)->toContain(
            'app/Modules/Fees/Actions/ConfirmPaymentClaim.php',
            'app/Modules/Fees/Actions/RejectPaymentClaim.php',
            'app/Modules/Fees/Support/ClaimCheck.php',
            'app/Modules/Fees/Actions/SendPaymentClaim.php',
            'app/Modules/Fees/Actions/SaveClaimAccounts.php',
            'app/Modules/Fees/Queries/ClaimJournal.php',
            'app/Modules/Fees/Queries/ChildFees.php',
            'app/Modules/Fees/Http/Api/V1/ChildGuard.php',
            'app/Modules/Fees/Support/ClaimsHomeCard.php',
            'app/Modules/Fees/Actions/SaveReminderSettings.php',
            'app/Modules/Fees/Actions/SendFeeReminders.php',
            'app/Modules/Fees/Queries/StudentsInArrears.php',
            'app/Modules/Fees/Support/ReminderRecipient.php',
            'app/Modules/Fees/Support/ReminderSettings.php',
            'app/Modules/Fees/Support/ReminderText.php',
        )
        // Stage 2 owner decisions D1 and D6 (phase review M2): what the Away list, the re-issue and the close decide.
        ->and(MutationScope::FILES)->toContain(
            'app/Modules/Fees/Queries/LeaverCharges.php',
            'app/Modules/Fees/Ledger/FeesCloseChecks.php',
            'app/Modules/Fees/Actions/ReissueCancelledMonths.php',
            'app/Modules/Fees/Actions/SettleAwayMonths.php',
        )
        // Stage 2 Part 3 Phase G fix wave (review I2): the principal's app's Actions and queries.
        ->and(MutationScope::NAMESPACES)->toContain('App\Modules\Overview\Actions', 'App\Modules\Overview\Queries')
        // Staff working calendar (design 2026-12-18): who a closure is for, the staff working day rule, each person's
        // working days and the switch's default.
        ->and(MutationScope::FILES)->toContain('app/Modules/School/Actions/SaveClosure.php', 'app/Modules/People/Actions/SaveStaff.php')
        ->and(MutationScope::classFiles('App\Modules\School\Calendar'))->toContain('app/Modules/School/Calendar/StaffWorkingCalendar.php')
        ->and(MutationScope::classFiles('App\Modules\Leave\Support'))->toContain('app/Modules/Leave/Support/WorkingDays.php');
});

it('takes in every module\'s Posting and Calculation directory, and the ledger\'s Verify', function (): void {
    // Where money is worked out or posted (plan, Global Constraints): a new one joins the scope in the task that adds it.
    expect(MutationScope::missingMoneyDirectories())->toBe([])
        // A directory not yet in scope is reported (a made-up module's); Banking's Posting joined in F1, its Calculation in F2.
        ->and(MutationScope::missingMoneyDirectories(['app/Modules/Banking/Posting', 'app/Modules/Payables/Posting', 'app/Modules/Fees/Posting', 'app/Modules/Ledger/Posting']))
        ->toBe([])
        ->and(MutationScope::missingMoneyDirectories(['app/Modules/Fees/Calculation', 'app/Modules/Banking/Calculation', 'app/Modules/Canary/Calculation']))
        ->toBe(['App\Modules\Canary\Calculation']);
});

it('mutates every namespace in the declared scope, at a score of 100', function (): void {
    $arguments = MutationScope::pestArguments('/tmp/clover.xml');
    $paths = array_merge(...array_map(
        fn (string $argument): array => explode(',', substr($argument, strlen('--path='))),
        array_values(array_filter($arguments, fn (string $argument): bool => str_starts_with($argument, '--path='))),
    ));

    expect($paths)->toBe([...array_map(MutationScope::path(...), MutationScope::NAMESPACES), ...MutationScope::FILES])
        ->and($arguments)->toContain('--mutate', '--parallel', '--min=100', '--covered-only', '--coverage-clover=/tmp/clover.xml');

    foreach (MutationScope::NAMESPACES as $namespace) {
        expect(MutationScope::classFiles($namespace))->not->toBeEmpty($namespace);
    }
    foreach (MutationScope::FILES as $file) {
        expect(is_file(base_path($file)))->toBeTrue($file);
    }
});

it('finds a file in scope that no test executed', function (): void {
    // Clover XML with one file per entry of $hits: path relative to backend/ => line => hit count.
    $cloverOf = function (array $hits): string {
        $files = '';
        /** @var array<string, array<int, int>> $hits */
        foreach ($hits as $path => $counts) {
            $lines = implode('', array_map(fn (int $count, int $line): string => "<line num=\"{$line}\" type=\"stmt\" count=\"{$count}\"/>", $counts, array_keys($counts)));
            $files .= '<file name="'.base_path($path).'">'.$lines.'</file>';
        }

        return "<?xml version=\"1.0\"?><coverage><project>{$files}</project></coverage>";
    };
    $files = [...array_merge(...array_map(MutationScope::classFiles(...), MutationScope::NAMESPACES)), ...MutationScope::FILES];
    [$first, $second] = array_values(array_diff($files, MutationScope::DECLARATION_ONLY));
    $named = MutationScope::FILES[0];
    $executed = array_fill_keys($files, [10 => 1, 11 => 0]);

    expect(MutationScope::unexecutedFiles($cloverOf($executed)))->toBe([])
        // --covered-only makes no mutant on a line no test ran, so a file nothing ran would pass unseen.
        ->and(MutationScope::unexecutedFiles($cloverOf([...$executed, $first => [10 => 0, 11 => 0]])))->toBe([$first])
        ->and(MutationScope::unexecutedFiles($cloverOf(array_diff_key($executed, [$second => true]))))->toBe([$second])
        // A file named on its own counts the same.
        ->and(MutationScope::unexecutedFiles($cloverOf(array_diff_key($executed, [$named => true]))))->toBe([$named])
        // A file that is only declarations has no statement to run, and is not asked for one.
        ->and(MutationScope::unexecutedFiles($cloverOf(array_diff_key($executed, array_flip(MutationScope::DECLARATION_ONLY)))))->toBe([])
        ->and(array_diff(MutationScope::DECLARATION_ONLY, $files))->toBe([]);
});

it('runs composer mutate in CI with a coverage driver, and lets nothing skip or excuse it', function (): void {
    $workflow = CiWorkflow::load();
    /** @var array{runs: array{steps: list<array{uses?: string, with?: array<string, string>}>}} $setup */
    $setup = Yaml::parseFile(base_path('../.github/actions/backend-setup/action.yml'));
    /** @var array{scripts: array<string, list<string>>} $composer */
    $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);

    expect($workflow->hasJob('mutation'))->toBeTrue();
    $job = $workflow->job('mutation');

    expect($job)->not->toHaveKey('if')
        ->and($job)->not->toHaveKey('continue-on-error')
        ->and($workflow->excusedSteps('mutation'))->toBe([])
        ->and(array_filter($workflow->stepsWith('mutation', 'uses', './.github/actions/backend-setup'), fn (array $step): bool => is_array($step['with'] ?? null) && ($step['with']['coverage'] ?? null) === 'pcov'))->toHaveCount(1)
        ->and($workflow->stepsWith('mutation', 'run', 'composer mutate'))->toHaveCount(1)
        ->and(array_filter($setup['runs']['steps'], fn (array $step): bool => str_starts_with($step['uses'] ?? '', 'shivammathur/setup-php') && ($step['with']['coverage'] ?? null) === '${{ inputs.coverage }}'))->toHaveCount(1)
        // The mutation runner reads the coverage of the whole suite in its own process: the serial limit (S271) as `test` has.
        ->and($composer['scripts']['mutate'])->toBe(['@test-db', '@putenv SMS_SERIAL_MEMORY_LIMIT=2G', '@php bin/mutate.php @additional_args']);
});

/**
 * What the mutation plugin hands each mutant's own test process, from the run's arguments: what its configuration
 * leaves (CliConfiguration::fromArguments), less the coverage options (MutationTest::start).
 *
 * @param  list<string>  $arguments
 * @return list<string>
 */
function mutantProcessArguments(array $arguments): array
{
    return array_values(array_filter((new CliConfiguration)->fromArguments($arguments), fn (string $argument): bool => ! str_starts_with($argument, '--coverage')));
}

/**
 * The exit code of a plain Pest process with $arguments, as a mutant's own, on a passing test file.
 *
 * @param  list<string>  $arguments
 */
function mutantProcessExit(array $arguments): int
{
    // Not a parallel worker's (this test may run in one): a mutant's process makes no worker database of its own.
    $result = Process::path(base_path())->timeout(120)->env(['PARATEST' => false, 'TEST_TOKEN' => false, 'UNIQUE_TEST_TOKEN' => false, 'LARAVEL_PARALLEL_TESTING' => false])
        ->run([PHP_BINARY, 'vendor/bin/pest', ...$arguments, 'tests/Modules/Fees/Calculation/MonthRangeTest.php']);

    return $result->exitCode() ?? -1;
}

it('hands each mutant\'s test process only options a plain run accepts, so a mutant can survive (C16 fix round 2, R-M1)', function (): void {
    // C6 to C16, `--passthru-php` (an option of parallel runs only) reached every mutant's own plain Pest process, which
    // refused it (exit 2) before running a test: every mutant was counted killed, and the gate could not fail.
    $arguments = mutantProcessArguments(MutationScope::pestArguments('/tmp/clover.xml'));
    expect(array_map(fn (string $argument): string => explode('=', $argument)[0], $arguments))->toBe(['--min']);

    // The canary: a mutant's process, with those options, runs a passing test file and passes; so a mutant no test
    // kills is reported alive. With the old option it dies before any test, as every mutant's did.
    expect(mutantProcessExit($arguments))->toBe(0)
        ->and(mutantProcessExit([...$arguments, ...mutantProcessArguments(["--passthru-php='-d' 'memory_limit=1G'"])]))->not->toBe(0);
});
