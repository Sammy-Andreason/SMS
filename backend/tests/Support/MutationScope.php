<?php

declare(strict_types=1);

namespace Tests\Support;

use Pest\Support\Coverage;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SimpleXMLElement;
use SplFileInfo;

/**
 * The namespaces the mutation job mutates (`composer mutate`, through bin/mutate.php; the CI `mutation` job). Every
 * covered mutant in them must be killed (`--min=100`). Only covered lines are mutated (`--covered-only`): line
 * coverage never counts a constant's value or a `match (true) {` opener as run, so their mutants could never be
 * tested. A whole file no test runs would then make no mutant at all, so bin/mutate.php also fails the run on a
 * file in scope that no test executed (unexecutedFiles). A truly equivalent mutant is ignored only by a
 * `// @pest-mutate-ignore: <Mutator>` comment on its line (the plugin reads every word after the colon as a
 * mutator name), with the written reason in the comment above. Later tasks widen the list (B4, B5, C5a, C7a, C16).
 * FILES names single classes mutated without the rest of their namespace (school roles phase end).
 */
final class MutationScope
{
    /** @var list<string> */
    public const array NAMESPACES = [
        'App\Platform\Money',
        'App\Modules\Fees\Calculation',
        'App\Modules\Fees\Posting',
        'App\Modules\Ledger\Calculation',
        'App\Modules\Ledger\Posting',
        'App\Modules\Ledger\Verify',
        'App\Modules\Payables\Calculation',
        'App\Modules\Payables\Posting',
        'App\Modules\Banking\Calculation',
        'App\Modules\Banking\Posting',
        'App\Modules\Website\Text',
        // The school calendar's school-day rule (Stage 2 part 1, A2): attendance and leave count days by it.
        'App\Modules\School\Calendar',
        // Stage 2 Part 1 Phase A fix wave: the idempotent middleware (a retried POST must not do its work twice) and
        // the push transport (what reaches FCM, and when a token is dropped).
        'App\Platform\Http\Idempotency',
        'App\Platform\Notifications\Push',
        // Offline attendance sync (Stage 2 part 1, B2): the conflict rule, the push and the one write path of marks.
        'App\Modules\Attendance\Sync',
        // Phase B+C mutation wave: the leave, month and summary Actions, the absence alert's listener and jobs, and the
        // discipline Actions (who is told, what is audited, which notes a parent may answer).
        'App\Modules\Attendance\Actions',
        'App\Modules\Attendance\Listeners',
        'App\Modules\Attendance\Jobs',
        'App\Modules\Discipline\Actions',
        // Stage 2 part 2 L1: the leave year, leave days (a part year's grant, a request's days) and the starting types.
        'App\Modules\Leave\Support',
        // Stage 2 part 2 L2: the leave ledger's one writer and the yearly opening (grant, carry-forward, lapse).
        'App\Modules\Leave\Ledger',
        // Stage 2 part 2 Phase L fix wave (review I2): the leave Actions, which hold every balance guard (ask, approve,
        // reject, cancel, adjust, the year start), and the leave queries, which read the balance and the closed year.
        'App\Modules\Leave\Actions',
        'App\Modules\Leave\Queries',
        // Owner decision D30 (review M6): the listener that lapses leave left from before when someone returns.
        'App\Modules\Leave\Listeners',
        // Stage 2 part 3 Phase G fix wave (review I2): the principal's app, its two Actions (decide leave, remind the
        // roll-call takers) and its four queries (what waits, how many, today's board and who is remindable).
        'App\Modules\Overview\Actions',
        'App\Modules\Overview\Queries',
    ];

    /**
     * Classes mutated on their own, relative to backend/: who may do what, from the school's roles (school roles phase
     * end, ruling R27). The rest of Platform\Authorization (the role Actions, PermissionRegistry, SchoolRoles,
     * BuiltInRoles, models, console and plumbing) is run by the suite but not mutated. Also how a phone number is read
     * and the one write a website visitor can make (website follow-ups, M8): Phone and ReceiveMessage.
     *
     * @var list<string>
     */
    public const array FILES = [
        'app/Platform/Authorization/AccessContext.php',
        'app/Platform/Authorization/RoleRules.php',
        'app/Platform/Authorization/SchoolAccess.php',
        'app/Platform/Authorization/SyncRolePermissions.php',
        'app/Platform/Identity/Phone.php',
        'app/Modules/Website/Actions/ReceiveMessage.php',
        // Phase A fix wave: which user's phone a push token reaches.
        'app/Platform/Notifications/PushTokens.php',
        // Stage 2 Part 2 Phase P fix wave: the staff record's private details (who may change or read the CID, the bank
        // account, the documents and the positions) and the end-date reminder that tells each date once. The rest of
        // People's Actions are run by the suite but not mutated.
        'app/Modules/People/Actions/AddStaffDocument.php',
        'app/Modules/People/Actions/ChangeStaffBankAccount.php',
        'app/Modules/People/Actions/ChangeStaffPosition.php',
        'app/Modules/People/Actions/DownloadStaffDocument.php',
        'app/Modules/People/Actions/SaveStaff.php',
        'app/Modules/People/Actions/VoidStaffDocument.php',
        'app/Modules/People/Jobs/RemindStaffEndDates.php',
        'app/Modules/People/Queries/StaffEndReminders.php',
        // Stage 2 part 2 Phase L fix wave (review I2): when each leave year opens, and how a ledger line reads back.
        'app/Modules/Leave/Jobs/OpenLeaveYears.php',
        'app/Modules/Leave/Models/LeaveLedgerLine.php',
        // Owner decision D30 (review M6): the restore that tells Leave someone is back, read from the locked row.
        'app/Modules/People/Actions/RestoreStaff.php',
        // Stage 2 part 2 landing: who takes a section's roll call on a day and answers its child leave (Phase D), and
        // the waiting child leave listed to that one person (review Minor 4). The rest of Attendance\Queries is
        // screens' and reports' reads, run by the suite but not mutated.
        'app/Modules/Attendance/Queries/RollCallTaker.php',
        'app/Modules/Attendance/Queries/ChildLeaveQueue.php',
        // Stage 2 part 3 F5: confirming and rejecting a parent's payment proof (one posts through RecordPayment), and
        // their shared check of who may decide it and whom it tells (P77: these three, not all of Fees\Actions).
        'app/Modules/Fees/Actions/ConfirmPaymentClaim.php',
        'app/Modules/Fees/Actions/RejectPaymentClaim.php',
        'app/Modules/Fees/Support/ClaimCheck.php',
        // Phase F fix wave (review minors 3 and 4): the rest of the claim Actions, the journal number rule, and the two
        // rules of what a parent may see of another family (the shared receipt, the child guard).
        'app/Modules/Fees/Actions/SendPaymentClaim.php',
        'app/Modules/Fees/Actions/SaveClaimAccounts.php',
        'app/Modules/Fees/Queries/ClaimJournal.php',
        'app/Modules/Fees/Queries/ChildFees.php',
        'app/Modules/Fees/Http/Api/V1/ChildGuard.php',
        'app/Modules/Fees/Support/ClaimsHomeCard.php',
        // Phase F fix wave: the overdue reminders, who is in arrears, who is told, and what they read.
        'app/Modules/Fees/Actions/SaveReminderSettings.php',
        'app/Modules/Fees/Actions/SendFeeReminders.php',
        'app/Modules/Fees/Queries/StudentsInArrears.php',
        'app/Modules/Fees/Support/ReminderRecipient.php',
        'app/Modules/Fees/Support/ReminderSettings.php',
        'app/Modules/Fees/Support/ReminderText.php',
        // Stage 2 owner decisions D1 and D6 (phase review M2): the leaver queries behind the Away list and the re-issue,
        // the fees close checks, and the two Actions that settle the months away and re-issue a return.
        'app/Modules/Fees/Queries/LeaverCharges.php',
        'app/Modules/Fees/Ledger/FeesCloseChecks.php',
        'app/Modules/Fees/Actions/ReissueCancelledMonths.php',
        'app/Modules/Fees/Actions/SettleAwayMonths.php',
        // Staff working calendar (design 2026-12-18): who a closure is for, everyone unless said. The staff working day
        // rule (School\Calendar\StaffWorkingCalendar), each person's working days (Leave\Support\WorkingDays) and the
        // switch's default (People's SaveStaff) are in scope above already.
        'app/Modules/School/Actions/SaveClosure.php',
    ];

    /**
     * Files in scope that hold a declaration and no statement a test could run: the Clover report can never show them
     * executed, and there is no mutant to make in them. unexecutedFiles() leaves them out.
     *
     * @var list<string>
     */
    public const array DECLARATION_ONLY = [
        // An interface and an enum: signatures and cases only.
        'app/Platform/Notifications/Push/PushTransport.php',
        'app/Platform/Notifications/Push/PushResult.php',
        // A promoted constructor with an empty body.
        'app/Platform/Http/Idempotency/ServerErrorRolledBack.php',
        'app/Modules/Leave/Queries/LeaveBalance.php',
    ];

    /**
     * What bin/mutate.php gives Pest: mutate the covered lines of the scope's directories, in parallel, and fail
     * below a score of 100 (one surviving mutant); and write the first run's coverage as Clover to $clover too. The
     * workers' memory limit is phpunit.xml's, as every test run's.
     * Asking for a coverage report stops the plugin adding its own, so its PHP report is named here as well.
     *
     * @return list<string>
     */
    public static function pestArguments(string $clover): array
    {
        return [
            '--mutate',
            '--parallel',
            '--min=100',
            '--covered-only',
            '--path='.implode(',', [...array_map(self::path(...), self::NAMESPACES), ...self::FILES]),
            '--coverage-php='.Coverage::getPath(),
            '--coverage-clover='.$clover,
        ];
    }

    /** The directories, under app/Modules/<Module>/, where money is worked out, posted or checked: always in scope. */
    private const array MONEY_DIRECTORIES = ['Posting', 'Calculation', 'Verify'];

    /**
     * The namespaces of $directories (relative to backend/; by default every app/Modules/<Module>/Posting, Calculation
     * and Verify there is) that are not in NAMESPACES, sorted.
     *
     * @param  list<string>|null  $directories
     * @return list<string>
     */
    public static function missingMoneyDirectories(?array $directories = null): array
    {
        $directories ??= array_map(
            fn (string $path): string => substr($path, strlen(self::root()) + 1),
            glob(self::root().'/app/Modules/*/{'.implode(',', self::MONEY_DIRECTORIES).'}', GLOB_BRACE | GLOB_ONLYDIR) ?: [],
        );

        $missing = [];
        foreach ($directories as $directory) {
            $namespace = 'App\\'.str_replace('/', '\\', substr($directory, strlen('app/')));
            if (! in_array($namespace, self::NAMESPACES, true)) {
                $missing[] = $namespace;
            }
        }
        sort($missing);

        return $missing;
    }

    /** The directory of a namespace under the `App\` PSR-4 root, relative to backend/, as `--path` takes it. */
    public static function path(string $namespace): string
    {
        return 'app/'.str_replace('\\', '/', substr($namespace, strlen('App\\')));
    }

    /** backend/, without the app: bin/mutate.php runs this with no container booted. */
    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * The PHP files of a namespace's directory, relative to backend/, sorted.
     *
     * @return list<string>
     */
    public static function classFiles(string $namespace): array
    {
        $directory = self::root().'/'.self::path($namespace);
        if (! is_dir($directory)) {
            return [];
        }

        $files = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = substr($file->getPathname(), strlen(self::root()) + 1);
            }
        }
        sort($files);

        return $files;
    }

    /**
     * The files in scope that the Clover report shows no test executing: not in it, or none of their statements run.
     *
     * @return list<string>
     */
    public static function unexecutedFiles(string $cloverXml): array
    {
        $hits = [];
        foreach ((new SimpleXMLElement($cloverXml))->xpath('//file') ?: [] as $file) {
            $counts = array_map(fn (SimpleXMLElement $line): int => (int) $line['count'], $file->xpath('line[@type="stmt"]') ?: []);
            $hits[(string) $file['name']] = array_sum($counts);
        }

        $files = [...array_merge(...array_map(self::classFiles(...), self::NAMESPACES)), ...self::FILES];

        return array_values(array_filter($files, fn (string $file): bool => ! in_array($file, self::DECLARATION_ONLY, true) && ($hits[self::root().'/'.$file] ?? 0) === 0));
    }
}
