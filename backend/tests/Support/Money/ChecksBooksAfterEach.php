<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use App\Modules\Ledger\Contracts\Finding;
use App\Modules\Ledger\Verify\LedgerVerifier;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

/**
 * After every test in the money folders (tests/Pest.php), ledger:verify in every school the test set as current
 * (CurrentSchool::observeForTests records them): an ordinary Action test also fails when it leaves the books wrong
 * (design 10.2). It runs from Pest's afterEach, inside the test's transaction, before the rollback (a tearDown hook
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

        $problems = [];
        foreach ($schools as $school) {
            $findings = app(CurrentSchool::class)->run($school, fn (): array => app(LedgerVerifier::class)->run()->findings());
            foreach ($findings as $finding) {
                $problems[] = "{$school->slug}: ".self::line($finding);
            }
        }

        if ($problems !== []) {
            throw new AssertionFailedError("ledger:verify after this test:\n".implode("\n", $problems));
        }
    }

    private static function line(Finding $finding): string
    {
        return "[{$finding->check}] {$finding->message}";
    }
}
