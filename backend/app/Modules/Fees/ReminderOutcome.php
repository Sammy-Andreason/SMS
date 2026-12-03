<?php

declare(strict_types=1);

namespace App\Modules\Fees;

/**
 * What one day's overdue reminder for a student came to (design 9.2; C13), fixed when it is written (the row is
 * insert-only): `sent`, handed to the Notifier (the SMS is queued once the run's transaction commits; whether the
 * gateway took it is its delivery's status, read through `delivery_id`); `skipped_cap`, the school's monthly SMS cap
 * stopped it and the run (D31); `skipped_no_phone`, none of the student's guardians has a phone; `failed`, the send
 * raised an error before anything was queued.
 *
 * Sent and no phone take the step (it is not tried again); the cap and a failure do not, so the step is owed again
 * the next run (ReminderSchedule).
 */
enum ReminderOutcome: string
{
    case Sent = 'sent';
    case SkippedCap = 'skipped_cap';
    case SkippedNoPhone = 'skipped_no_phone';
    case Failed = 'failed';

    /** @return list<self> the outcomes that take their step */
    public static function taking(): array
    {
        return [self::Sent, self::SkippedNoPhone];
    }

    public function label(): string
    {
        return (string) __('fees.reminders.outcome.'.$this->value);
    }
}
