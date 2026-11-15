<?php

declare(strict_types=1);

namespace App\Platform\Files;

/**
 * How long a stored file is kept (ARCHITECTURE 9.1, 22). Retention is the owner's decision: every file is kept
 * until the owner chooses otherwise, and receipts, payslips, bills and report cards are always kept. A class for
 * deletable files (marked homework photos, say) joins this list with the deletion job that honours it.
 */
enum FileRetention: string
{
    case Keep = 'keep';
}
