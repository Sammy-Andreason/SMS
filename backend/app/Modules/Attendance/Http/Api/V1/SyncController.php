<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Http\Api\V1;

use App\Modules\Attendance\Sync\ApplySyncBatch;
use App\Modules\Attendance\Sync\SyncBatch;
use App\Platform\Http\Problem;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The staff app's offline attendance sync (ARCH 6.3). The route needs attendance.sync; each session and event is then
 * checked on its own (S25), so one refused event never refuses the others.
 */
#[Group('Attendance')]
final class SyncController
{
    /** At most this many events in one push. */
    public const int MAX_EVENTS = 500;

    /**
     * Push sessions and marks.
     *
     * The sessions and mark events the phone recorded offline, in the order it recorded them. A session that exists
     * already for its section, date, kind and period answers the stored id: the phone rewrites its reference. Each
     * event answers `applied`, `superseded` (a later-recorded mark stands), `held_for_review` (too old, or in a
     * finalised month: the office decides) or `rejected` with a `code` (nothing stored; it may be sent again), with
     * the student's mark as this push left it. An event id already stored answers its stored outcome and changes
     * nothing, so a push may be repeated safely; the phone deletes an outbox row only once it has an answer for it.
     * Someone with no role in the school gets 403 `school.forbidden` for the whole push: the app keeps those rows and
     * shows them, sendable again if access returns. `cursor` is the school's attendance change number after this
     * push; it is not a pull cursor (other phones' changes below it may not have been pulled yet).
     *
     * @throws Problem 409 resource.id_conflict
     */
    public function push(Request $request, ApplySyncBatch $apply): JsonResponse
    {
        $request->validate([
            'device_id' => ['required', 'uuid'],
            // RFC 3339, with its offset.
            'device_sent_at' => ['required', 'date'],
            'sessions' => ['present', 'array', 'max:'.self::MAX_EVENTS],
            'sessions.*.id' => ['required', 'uuid'],
            'sessions.*.section_id' => ['required', 'uuid'],
            'sessions.*.date' => ['required', 'date_format:Y-m-d'],
            'sessions.*.kind' => ['required', 'in:morning,period'],
            'sessions.*.period_no' => ['nullable', 'integer', 'between:1,12', 'required_if:sessions.*.kind,period', 'prohibited_if:sessions.*.kind,morning'],
            'sessions.*.subject_id' => ['nullable', 'uuid', 'prohibited_if:sessions.*.kind,morning'],
            'events' => ['present', 'array', 'max:'.self::MAX_EVENTS],
            'events.*.id' => ['required', 'uuid'],
            'events.*.session_id' => ['required', 'uuid'],
            'events.*.enrolment_id' => ['required', 'uuid'],
            'events.*.status' => ['required', 'in:present,absent,leave,left_early'],
            'events.*.left_at_period' => ['nullable', 'integer', 'between:1,12'],
            'events.*.recorded_at_device' => ['required', 'date'],
        ]);

        $sessions = [];
        foreach (self::rows($request->input('sessions')) as $session) {
            $sessions[] = [
                'id' => strtolower(self::text($session['id'])),
                'section_id' => strtolower(self::text($session['section_id'])),
                'date' => self::text($session['date']),
                'kind' => self::text($session['kind']),
                'period_no' => self::number($session['period_no'] ?? null),
                'subject_id' => isset($session['subject_id']) ? strtolower(self::text($session['subject_id'])) : null,
            ];
        }

        $events = [];
        foreach (self::rows($request->input('events')) as $event) {
            $events[] = [
                'id' => strtolower(self::text($event['id'])),
                'session_id' => strtolower(self::text($event['session_id'])),
                'enrolment_id' => strtolower(self::text($event['enrolment_id'])),
                'status' => self::text($event['status']),
                'left_at_period' => self::number($event['left_at_period'] ?? null),
                'recorded_at_device' => CarbonImmutable::parse(self::text($event['recorded_at_device'])),
            ];
        }

        $batch = new SyncBatch(strtolower(self::text($request->input('device_id'))), CarbonImmutable::parse(self::text($request->input('device_sent_at'))), $sessions, $events);

        return $apply->handle($batch)->response($request);
    }

    /** @return list<array<array-key, mixed>> */
    private static function rows(mixed $rows): array
    {
        return array_values(array_filter(is_array($rows) ? $rows : [], is_array(...)));
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function number(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
