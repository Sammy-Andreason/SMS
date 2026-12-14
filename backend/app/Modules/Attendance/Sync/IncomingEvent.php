<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Sync;

use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\Models\AttendanceMarkEvent;
use Carbon\CarbonImmutable;

/** A mark event as the conflict rule weighs it: one just pushed, or one stored (the current winner, a held one). */
final readonly class IncomingEvent
{
    public function __construct(
        public string $id,
        public string $sessionId,
        public string $enrolmentId,
        public MarkStatus $status,
        public ?int $leftAtPeriod,
        public CarbonImmutable $recordedAtDevice,
        public CarbonImmutable $deviceSentAt,
        public CarbonImmutable $receivedAt,
        public CarbonImmutable $effective,
    ) {}

    /** The event whose mark stands on $mark, or null for a default mark or none (S20). */
    public static function standing(AttendanceMark $mark): ?self
    {
        return $mark->winning_event_id === null ? null : self::of(AttendanceMarkEvent::query()->findOrFail($mark->winning_event_id));
    }

    /** A stored event, its times as stored (to the microsecond). */
    public static function of(AttendanceMarkEvent $event): self
    {
        return new self(
            $event->id,
            $event->session_id,
            $event->enrolment_id,
            $event->status,
            $event->left_at_period,
            $event->recorded_at_device->toImmutable(),
            $event->device_sent_at->toImmutable(),
            $event->received_at->toImmutable(),
            $event->effective_recorded_at->toImmutable(),
        );
    }
}
