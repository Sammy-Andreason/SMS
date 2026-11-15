<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * Where a charge came from (design 3.6): `schedule`, made by dues generation from the schedule and calendar (C5b);
 * `ad_hoc`, added by hand (C9); `opening`, a student's arrears brought in from the old books (C15); `module`, raised
 * by another module through ChargeCreator, keyed by its origin (C9). The no-overlap rule and the one admission fee per
 * student hold for `schedule` charges only.
 */
enum ChargeSource: string
{
    case Schedule = 'schedule';
    case AdHoc = 'ad_hoc';
    case Opening = 'opening';
    case Module = 'module';
}
