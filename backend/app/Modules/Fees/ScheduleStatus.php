<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * A fee schedule version's state (design 3.3): a `draft` the accountant edits, then `published` with its effective
 * month, after which neither it nor its lines and plan terms ever change (fee_schedule_versions_freeze,
 * ScheduleTriggers).
 */
enum ScheduleStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
}
