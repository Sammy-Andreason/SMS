<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * What one day's overdue reminder for a student came to (design 9.2; C13), fixed when it is written (the row is
 * insert-only): `sent`, handed to the Notifier (the SMS is queued once the run's transaction commits; whether the
 * gateway took it is its delivery's status, read through `delivery_id`); `skipped_cap`, the school's monthly SMS cap
 * stopped it and the run (D31); `skipped_no_phone`, none of the student's guardians has a phone; `failed`, the send
 * raised an error before anything was queued. By the app (`fees.reminders.channel` = `app`; Stage 2 part 3, P24):
 * `notified`, told through the Notifier's inbox, push and email (no delivery is named: notify() returns none);
 * `skipped_no_parent`, the student has no current guardian.
 *
 * Sent, notified, no phone and no parent take the step (it is not tried again); the cap and a failure do not, so the
 * step is owed again the next run (ReminderSchedule). Sent and notified both count as told for the minimum gap
 * (StudentsInArrears' `last_sent`).
 */
enum ReminderOutcome: string
{
    /**
     * The audit event of a reminder run, with its counts (design 6.4: `fees.reminder.run`, one per run, not one per
     * SMS): the day's "done" mark (SendFeeRemindersJob::isDue) and what the cap tab reads (NeedsAttention::capStopped).
     * Beside the outcomes, so a query reads it without importing the Action (C13 review N1).
     */
    public const string RUN_AUDIT = 'fees.reminder.run';

    case Sent = 'sent';
    case SkippedCap = 'skipped_cap';
    case SkippedNoPhone = 'skipped_no_phone';
    case Failed = 'failed';
    case Notified = 'notified';
    case SkippedNoParent = 'skipped_no_parent';

    /** @return list<self> the outcomes that take their step */
    public static function taking(): array
    {
        return [self::Sent, self::SkippedNoPhone, self::Notified, self::SkippedNoParent];
    }

    /** @return list<self> the outcomes that told the family, which the minimum gap counts from */
    public static function told(): array
    {
        return [self::Sent, self::Notified];
    }

    public function label(): string
    {
        return (string) __('fees.reminders.outcome.'.$this->value);
    }
}
