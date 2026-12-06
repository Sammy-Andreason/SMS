<?php

declare(strict_types=1);

namespace App\Modules\Banking;

/**
 * How a statement line was matched to a journal line (design 3.10, D45; plan F3a): by the matcher on the same reference
 * and amount (confirmed at once), by the matcher on the same amount within the date window (proposed for the
 * accountant), or by the accountant by hand (confirmed at once).
 */
enum MatchMethod: string
{
    case AutoReference = 'auto_reference';
    case AutoAmount = 'auto_amount';
    case Manual = 'manual';
}
