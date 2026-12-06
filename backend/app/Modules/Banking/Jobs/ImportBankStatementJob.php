<?php

declare(strict_types=1);

namespace App\Modules\Banking\Jobs;

use App\Modules\Banking\Actions\ImportStatement;
use App\Modules\Banking\Models\BankStatementImport;
use App\Modules\Banking\StatementImportStatus;
use App\Platform\Tenancy\Jobs\ImportJob;
use Illuminate\Support\Facades\DB;

/**
 * Imports a statement of more than ImportStatement::IN_REQUEST_MAX lines (design 9.1; plan F2) on the imports queue,
 * carrying only the waiting import's id (Platform\Tenancy\Jobs\ImportJob: one try, the school set by SchoolJob's
 * middleware, failed() in the job's school). In one transaction, ImportStatement::runQueued(): only an import still
 * queued, as its uploader while they may still import, from the stored file (FileStore::contents), never the upload;
 * a refusal fails the import with the reason, for the person who imported it to see on the statements list.
 */
final class ImportBankStatementJob extends ImportJob
{
    public function handle(ImportStatement $statements): void
    {
        DB::transaction(fn () => $statements->runQueued($this->importId));
    }

    protected function stopped(): void
    {
        $import = BankStatementImport::query()->whereKey($this->importId)->lockForUpdate()->first();
        if ($import?->status === StatementImportStatus::Queued) {
            $import->fail([0 => [(string) __('banking.statement.import.stopped')]]);
        }
    }
}
