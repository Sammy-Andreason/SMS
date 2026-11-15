<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use App\Modules\Ledger\Contracts\Finding;
use App\Modules\Ledger\Verify\LedgerVerifier;
use App\Platform\Tenancy\CurrentSchool;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

/**
 * After every test in the money folders (tests/Pest.php), ledger:verify for the school the test left current, if
 * any: an ordinary Action test also fails when it leaves the books wrong (design 10.2). It runs from Pest's
 * afterEach, inside the test's transaction, before the rollback (a tearDown hook would run after it, on empty
 * books). A test that already failed is left as it failed; one that breaks the books on purpose says so, with the
 * reason, through leaveUnchecked() (leaveBooksUnchecked() in a test). The reason is kept in the test's own
 * application, so it ends with the test.
 */
final class ChecksBooksAfterEach
{
    private const string UNCHECKED = 'tests.books_unchecked_because';

    public static function leaveUnchecked(string $reason): void
    {
        app()->instance(self::UNCHECKED, $reason);
    }

    public static function afterTest(TestCase $test): void
    {
        if (app()->bound(self::UNCHECKED) || ! $test->status()->isSuccess()) {
            return;
        }

        $school = app(CurrentSchool::class)->get();
        if ($school === null) {
            return;
        }

        $findings = app(LedgerVerifier::class)->run()->findings();
        if ($findings !== []) {
            throw new AssertionFailedError("ledger:verify after this test, in school {$school->slug}:\n".implode("\n", array_map(fn (Finding $finding): string => "[{$finding->check}] {$finding->message}", $findings)));
        }
    }
}
