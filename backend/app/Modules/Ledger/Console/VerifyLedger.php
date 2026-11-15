<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Console;

use App\Modules\Ledger\Verify\LedgerVerifier;
use App\Platform\Tenancy\Console\SchoolCommand;
use App\Platform\Tenancy\Models\School;

/**
 * `ledger:verify --school=<slug>` or `--all-schools`: checks each school's books (LedgerVerifier) here and now,
 * prints what it finds, and exits non-zero on any finding. Read-only. The nightly run is VerifyLedgerJob, queued per
 * school (routes/console.php).
 */
final class VerifyLedger extends SchoolCommand
{
    protected $signature = 'ledger:verify';

    protected $description = 'Check each school\'s books: balance, numbering, closed months, reversals and subledgers';

    protected function handleForSchool(School $school): int
    {
        $result = app(LedgerVerifier::class)->run();

        if ($result->passed()) {
            $this->components->info($school->slug.': '.__('ledger.verify.passed'));

            return self::SUCCESS;
        }

        $this->components->error($school->slug.': '.__('ledger.verify.failed', ['count' => count($result->findings())]));
        foreach ($result->findings() as $finding) {
            $this->line("  [{$finding->check}] {$finding->message}");
        }

        return self::FAILURE;
    }
}
