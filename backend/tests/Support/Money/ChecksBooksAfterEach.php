<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use App\Modules\Ledger\Verify\LedgerVerifier;
use App\Platform\Database\ConstraintMode;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

/**
 * After every test that reaches the database (tests/Pest.php: Modules, Platform and Feature, so a posting test
 * placed anywhere is checked; GuardRails make one factory row of every model, never whole documents), first every
 * deferred check (when the test wrote in one school at most), as the commit the test never reaches would
 * run them, then ledger:verify in every school the test set as current (CurrentSchool::observeForTests records
 * them): an ordinary Action test also fails when it leaves a document or the books wrong (design 10.2). It runs from Pest's afterEach, inside the test's transaction, before the rollback (a tearDown hook
 * would run after it, on empty books). A test that already failed is left as it failed; one that breaks the books
 * on purpose says so, with the reason, through leaveUnchecked().
 */
final class ChecksBooksAfterEach
{
    private static ?string $uncheckedBecause = null;

    /** @var array<string, School> by id */
    private static array $schools = [];

    public static function beforeTest(): void
    {
        self::$schools = [];
        self::$uncheckedBecause = null;
        CurrentSchool::observeForTests(function (School $school): void {
            self::$schools[$school->id] = $school;
        });
    }

    /** Leaves this test's books unchecked: it breaks them on purpose, as $reason says. */
    public static function leaveUnchecked(string $reason): void
    {
        self::$uncheckedBecause = $reason;
    }

    public static function afterTest(TestCase $test): void
    {
        CurrentSchool::observeForTests(null);
        $schools = self::$schools;
        $unchecked = self::$uncheckedBecause !== null;
        self::$schools = [];
        self::$uncheckedBecause = null;

        if ($unchecked || ! $test->status()->isSuccess()) {
            return;
        }

        // The deferred checks first, as the commit the test never reaches would run them (a document's lines, C7a),
        // in the school whose rows they read: a commit is always inside one school (CurrentSchool refuses a switch
        // in a transaction), and under row-level security a check run elsewhere sees no rows. A test that wrote in
        // several schools inside its one wrapping transaction has no such commit, so only its books are verified.
        if (count($schools) <= 1) {
            try {
                $school = array_values($schools)[0] ?? null;
                $school === null ? ConstraintMode::checkAll() : app(CurrentSchool::class)->run($school, fn () => ConstraintMode::checkAll());
            } catch (QueryException $e) {
                throw new AssertionFailedError("A deferred check fails after this test, as it would at commit:\n".$e->getMessage());
            }
        }

        $problems = [];
        foreach ($schools as $school) {
            foreach (app(CurrentSchool::class)->run($school, fn (): array => app(LedgerVerifier::class)->run()->lines()) as $line) {
                $problems[] = "{$school->slug}: {$line}";
            }
        }

        if ($problems !== []) {
            throw new AssertionFailedError("ledger:verify after this test:\n".implode("\n", $problems));
        }
    }
}
