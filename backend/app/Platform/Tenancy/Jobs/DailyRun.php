<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Jobs;

use App\Platform\Audit\Models\AuditEvent;
use Carbon\CarbonImmutable;

/**
 * A school's once-a-day job whose run audit is also its "done" mark (dues generation, overdue reminders): the run
 * writes $action with `as_of` its school's day when it has finished, and is due again only once no such event exists
 * for the day (simplify C13 #1: the one statement of the mark).
 */
final class DailyRun
{
    /** Whether a run audited as $action has finished for the current school's $day. */
    public static function doneOn(string $action, CarbonImmutable $day): bool
    {
        return AuditEvent::query()->where('action', $action)->where('after->as_of', $day->toDateString())->exists();
    }
}
