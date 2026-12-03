<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * Where an opening balances import is (C15, as the student import, Task 16). validating: the uploaded file is being
 * read and checked (Jobs\ValidateOpeningImport). validated: every row passed, so it may be committed. failed: the file
 * or a row has errors (or the commit was refused), nothing was saved. committing: confirmed, being saved
 * (Jobs\CommitOpeningImport). committed: saved, and its stored rows purged.
 */
enum OpeningImportStatus: string
{
    case Validating = 'validating';
    case Validated = 'validated';
    case Failed = 'failed';
    case Committing = 'committing';
    case Committed = 'committed';

    /** Whether a job is still working on it (the screen polls). */
    public function inProgress(): bool
    {
        return $this === self::Validating || $this === self::Committing;
    }
}
