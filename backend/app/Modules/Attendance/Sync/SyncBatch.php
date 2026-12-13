<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Sync;

use Carbon\CarbonImmutable;

/**
 * One sync push as the phone sent it (SyncController checks its shape): the sessions it made offline and its mark
 * events, in the order it recorded them. Ids are lower case.
 *
 * @phpstan-type SessionInput array{id: string, section_id: string, date: string, kind: string, period_no: int|null, subject_id: string|null}
 * @phpstan-type EventInput array{id: string, session_id: string, enrolment_id: string, status: string, left_at_period: int|null, recorded_at_device: CarbonImmutable}
 */
final readonly class SyncBatch
{
    /**
     * @param  list<SessionInput>  $sessions
     * @param  list<EventInput>  $events
     */
    public function __construct(
        public string $deviceId,
        public CarbonImmutable $deviceSentAt,
        public array $sessions,
        public array $events,
    ) {}
}
