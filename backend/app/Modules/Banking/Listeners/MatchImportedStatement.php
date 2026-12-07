<?php

declare(strict_types=1);

namespace App\Modules\Banking\Listeners;

use App\Modules\Banking\Events\StatementImported;
use App\Modules\Banking\Jobs\MatchBankLinesJob;

/**
 * After a statement is imported (StatementImported, dispatched once its transaction commits, in the request or in
 * ImportBankStatementJob): queues the matcher for its bank (MatchBankLinesJob, design 9.1), so a matcher that fails
 * never looks like a failed import, which has already committed. With the `sync` queue (tests, local development) the
 * job runs at once, so a matcher error reaches the import's caller there, after the import has committed.
 */
final class MatchImportedStatement
{
    public function handle(StatementImported $event): void
    {
        MatchBankLinesJob::dispatch($event->statement->bank_account_id);
    }
}
