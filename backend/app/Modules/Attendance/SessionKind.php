<?php

declare(strict_types=1);

namespace App\Modules\Attendance;

/**
 * Which attendance a session holds: the day's morning roll call (no period number) or one period's (numbered 1 to
 * 12). ARCH 6.1's `enrichment` kind is not built in Stage 2 (S54).
 */
enum SessionKind: string
{
    case Morning = 'morning';
    case Period = 'period';
}
