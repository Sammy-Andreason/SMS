<?php

declare(strict_types=1);

namespace App\Modules\Banking;

/**
 * Where a statement imported in the background stands (ImportBankStatementJob; plan F2): waiting for the job, imported
 * (its statement made), or refused or stopped (its errors say why, for the person who imported it).
 */
enum StatementImportStatus: string
{
    case Queued = 'queued';

    case Imported = 'imported';

    case Failed = 'failed';

    /** Whether the job is still to run: the list refreshes itself while one is. */
    public function inProgress(): bool
    {
        return $this === self::Queued;
    }
}
