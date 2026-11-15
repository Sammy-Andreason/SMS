<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/** The Fees permissions its own code checks (module.php registers them all, D33). */
final class FeesPermission
{
    /** Fees setup (design 7.1): the start page, heads, concession types, the schedule and (C3) the calendar. */
    public const string SETUP = 'fees.setup.manage';
}
