<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Jobs;

use App\Modules\Ledger\Contracts\Finding;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Verify\LedgerVerifier;
use App\Platform\Audit\AuditWriter;
use App\Platform\Tenancy\Jobs\SchoolJob;

/**
 * Nightly, per school with the ledger on (routes/console.php): checks the school's books (LedgerVerifier) and, when
 * anything is wrong, writes `ledger.verify.failed` to the school's audit log with what was found, for the
 * accountant's banner (L2); books that check out write `ledger.verify.passed` with how many journals it read, so
 * "last verified" can be shown (the event's time). Read-only on the books. ledger:verify on the console writes
 * nothing.
 */
final class VerifyLedgerJob extends SchoolJob
{
    public const string SCHEDULE = 'ledger:verify-nightly';

    public const string FAILED = 'ledger.verify.failed';

    public const string PASSED = 'ledger.verify.passed';

    public function handle(LedgerVerifier $verifier, AuditWriter $audit): void
    {
        $result = $verifier->run();

        if ($result->passed()) {
            $audit->record(self::PASSED, after: ['journals' => Journal::query()->count()]);

            return;
        }

        $audit->record(self::FAILED, after: [
            'findings' => array_map(fn (Finding $finding): array => ['check' => $finding->check, 'message' => $finding->message], $result->findings()),
        ]);
    }
}
