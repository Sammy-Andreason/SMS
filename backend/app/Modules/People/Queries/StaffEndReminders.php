<?php

declare(strict_types=1);

namespace App\Modules\People\Queries;

use App\Modules\People\Models\StaffEndReminder;
use App\Modules\People\StaffEndKind;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Str;

/**
 * The once-only write of RemindStaffEndDates (P5, T13). `staff_end_reminders` is insert-only, so a reminder already
 * written is skipped by `ON CONFLICT DO NOTHING` on its unique key (staff, kind, end date), never selected FOR UPDATE:
 * a second run, or two at once, inserts nothing and so tells nobody.
 */
final class StaffEndReminders
{
    /** Writes the reminder of $staffId's $kind end on $endsOn; whether it is new (false when already written). */
    public static function insertNew(string $staffId, StaffEndKind $kind, string $endsOn): bool
    {
        $now = now();

        return StaffEndReminder::query()->insertOrIgnore([
            // A bulk insert runs no model events: the id, school and timestamps are set here.
            'id' => Str::uuid7()->toString(),
            'school_id' => app(CurrentSchool::class)->require()->id,
            'staff_id' => $staffId,
            'kind' => $kind->value,
            'ends_on' => $endsOn,
            'sent_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]) === 1;
    }
}
