<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Jobs\CommitOpeningImport;
use App\Modules\Fees\Models\FeeOpeningImport;
use App\Modules\Fees\OpeningImportStatus;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * The "Import" button of the opening balances import (C15, as ConfirmStudentImport): fees.setup.manage; under a lock
 * on the import, refuses unless it is validated with no errors (`import`, `fees.opening.import.not_ready`), then marks
 * it committing and queues CommitOpeningImport, once.
 */
final readonly class ConfirmOpeningImport
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(FeeOpeningImport $import): void
    {
        $this->current->require();
        AccessContext::require(FeesPermission::SETUP);

        Transactions::run(function () use ($import): void {
            $locked = FeeOpeningImport::query()->whereKey($import->id)->lockForUpdate()->first();
            if ($locked === null || ! $locked->isReady()) {
                throw new FieldError('import', 'fees.opening.import.not_ready');
            }

            $locked->fill(['status' => OpeningImportStatus::Committing])->save();
            CommitOpeningImport::dispatch($locked->id);
        });
    }
}
