<?php

declare(strict_types=1);

namespace App\Modules\Banking;

/**
 * Where a match stands (design 3.10; plan F3a): proposed by the matcher and waiting for the accountant, or confirmed. A
 * proposal moves to confirmed only (ConfirmMatch); a proposal turned down, or a wrong match, is voided (VoidMatch).
 */
enum MatchStatus: string
{
    case Proposed = 'proposed';
    case Confirmed = 'confirmed';
}
