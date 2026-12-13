<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Queries\Schema;

use Illuminate\Support\Facades\DB;

/**
 * The partial index of the held events still waiting for a decision, oldest first (the review list). The Blueprint has
 * no partial non-unique index, so the migration makes it here (raw SQL lives in Queries).
 */
final class HeldEventsIndex
{
    public const string NAME = 'attendance_mark_events_waiting_index';

    public static function create(): void
    {
        DB::statement('create index '.self::NAME." on attendance_mark_events (school_id, received_at) where outcome = 'held_for_review' and review_decision is null");
    }
}
