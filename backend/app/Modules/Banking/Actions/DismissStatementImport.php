<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankStatementImport;
use App\Modules\Banking\StatementImportStatus;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Clears a refused background import from the statements list (plan F2 fix round 1, review M10): only one that
 * failed, and only by the person who imported it (banking.statement.import); refused otherwise
 * (`import|banking.statement.import.not_dismissable`). The row is a Draft and stays, marked dismissed, with its stored
 * file (files are kept, insert-only; the row still names it).
 */
final readonly class DismissStatementImport
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(BankStatementImport $import): BankStatementImport
    {
        $this->current->require();
        $userId = AccessContext::require(BankingPermission::STATEMENT)->userId;

        return Transactions::run(function () use ($import, $userId): BankStatementImport {
            $locked = BankStatementImport::query()->whereKey($import->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== StatementImportStatus::Failed || $locked->uploaded_by_user_id !== $userId || $locked->dismissed_at !== null) {
                throw new FieldError('import', 'banking.statement.import.not_dismissable');
            }
            $locked->fill(['dismissed_at' => now()])->save();
            $import->setRawAttributes($locked->getAttributes(), true);

            return $locked;
        });
    }
}
