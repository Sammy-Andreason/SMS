<?php

declare(strict_types=1);

namespace App\Modules\Banking\Jobs;

use App\Modules\Banking\Actions\ImportStatement;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementImport;
use App\Modules\Banking\Parsers\StatementRefused;
use App\Modules\Banking\StatementImportStatus;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\ImportJob;
use Illuminate\Support\Facades\DB;

/**
 * Imports a statement of more than ImportStatement::IN_REQUEST_MAX lines (design 9.1; plan F2) on the imports queue,
 * carrying only the waiting import's id (Platform\Tenancy\Jobs\ImportJob: one try, the school set by SchoolJob's
 * middleware, failed() in the job's school). The file is read back from the store (FileStore::contents), never from
 * the upload.
 *
 * In one transaction under a lock on the import: only an import still queued (a second run does nothing); as its
 * uploader, while they may still import statements (their access resolved afresh; refused on the file as a whole
 * otherwise); then ImportStatement::importStored() in a savepoint of its own: a refusal (a row the reader cannot read,
 * balances that do not add up, the same file already imported) takes its writes back and fails the import with the
 * reason, for the person who imported it to see on the statements screen. Safe to run again after a crash: the
 * statement is made once per stored file, its lines once per hash (ON CONFLICT DO NOTHING).
 */
final class ImportBankStatementJob extends ImportJob
{
    public function handle(ImportStatement $statements, SchoolAccess $access, CurrentSchool $current): void
    {
        DB::transaction(function () use ($statements, $access, $current): void {
            $import = BankStatementImport::query()->whereKey($this->importId)->lockForUpdate()->first();
            if ($import === null || $import->status !== StatementImportStatus::Queued) {
                return;
            }

            $uploader = User::query()->find($import->uploaded_by_user_id);
            if ($uploader === null || ! $access->resolve($uploader, $current->require())->can(BankingPermission::STATEMENT)) {
                $import->fail([0 => [(string) __('banking.statement.import.not_allowed')]]);

                return;
            }

            try {
                // Its own savepoint: a refusal takes back whatever the import wrote before it.
                $statement = DB::transaction(fn (): BankStatement => $statements->importStored($import, $uploader->id));
            } catch (StatementRefused $refused) {
                $import->fail([$refused->row => [$refused->reason()]]);

                return;
            } catch (FieldError $refused) {
                $import->fail([0 => [$refused->message()]]);

                return;
            }

            $import->fill(['status' => StatementImportStatus::Imported, 'bank_statement_id' => $statement->id])->save();
        });
    }

    protected function stopped(): void
    {
        $import = BankStatementImport::query()->whereKey($this->importId)->lockForUpdate()->first();
        if ($import?->status === StatementImportStatus::Queued) {
            $import->fail([0 => [(string) __('banking.statement.import.stopped')]]);
        }
    }
}
