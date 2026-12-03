<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The claim on one student's reminder for one day (C13 carry 12): a transaction-scoped advisory lock, taken first in
 * the student's reminder transaction (SendFeeReminders), before it looks for the day's row. `fee_reminders` is
 * insert-only, so it cannot be row-locked, and its outcome is known only after the send; so two runs at once (two
 * workers, a run and a retry) serialise on this lock instead: the second waits until the first has committed its row,
 * then finds it and sends nothing. The unique key (school, student, day) is the backstop. No other writer takes it,
 * so it sits ahead of the module's lock order without crossing it.
 */
final class ReminderClaims
{
    public static function claim(string $studentId, CarbonImmutable $day): void
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['fee_reminder:'.$studentId.':'.$day->toDateString()]);
    }
}
