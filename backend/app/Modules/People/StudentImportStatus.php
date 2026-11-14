<?php

declare(strict_types=1);

namespace App\Modules\People;

/**
 * Where a student import is (Task 16). validating: the uploaded file is being read and checked (ValidateStudentImport).
 * validated: every row passed, so it may be committed. failed: the file or a row has errors (or the commit was
 * refused), nothing was saved and the file must be fixed and uploaded again. committing: confirmed, being saved
 * (CommitStudentImport). committed: saved, and its stored rows purged.
 */
enum StudentImportStatus: string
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
