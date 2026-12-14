<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Http\Api\V1;

use App\Modules\Attendance\Sync\ApplySyncBatch;
use App\Modules\Attendance\Sync\SyncBatch;
use App\Modules\Attendance\Sync\SyncPull;
use App\Platform\Http\Problem;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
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

    /** A pull cursor: a whole change number, 0 or more, that fits a bigint (18 digits do). */
    private const string CURSOR = '/^(0|[1-9][0-9]{0,17})$/';

    /**
     * Pull sections, rosters, sessions and marks.
     *
     * What the app keeps for offline roll calls: the sections whose morning roll call the caller takes today
     * (`takes_roll_call`), and, with period attendance on and periods the caller's to take, every other current
     * section for its periods; each with today's roster. Every session of those sections from `review_window_from`
     * (the first day a push changes without review) to `today`, and their marks changed after `cursor`.
     *
     * Send back the `cursor` of the last pull, or none (0) for everything. Only a pull's own `cursor` resumes a pull:
     * a push answer's `cursor` may be past another phone's changes that this phone has not pulled. A cursor holds for
     * the sections and window it was earned in: when `sections` names a section the phone did not have, or
     * `review_window_from` is earlier than before, pull again from 0. The cursor is a change number, never a time.
     */
    #[QueryParameter('cursor', 'The `cursor` of the last pull: a whole number, 0 or more. None for everything (0).', type: 'string')]
    public function pull(Request $request, SyncPull $pull): JsonResponse
    {
        $request->validate([
            'cursor' => ['sometimes', 'string', 'regex:'.self::CURSOR],
        ]);

        return $pull->handle((int) self::text($request->query('cursor', '0')))->response($request);
    }

    /**
     * Push sessions and marks.
     *
     * The sessions and mark events the phone recorded offline, in the order it recorded them. A session that exists
     * already for its section, date, kind and period answers the stored id: the phone rewrites its reference. Each
     * event answers `applied`, `superseded` (a later-recorded mark stands), `held_for_review` (the office decides:
     * the session existed before this push and its date is in a finalised month, or more than the review window of
     * school days back; a first roll call of a day, its session made in this push, is never held for its age) or
     * `rejected` with a `code` (nothing stored; it may be sent again), with the student's mark as this push left it.
     * A session whose section is not a current one, whose `subject_id` names no subject here, or whose id names
     * another session, is not made, and its events answer `rejected` with `unknown_session`. No session is made in a
     * finalised month: its events answer `rejected` with `month_finalised`, and the phone keeps them. A date outside
     * the section's academic year answers `not_a_school_day`. An event id already stored answers its stored outcome
     * and changes nothing, so a push may be repeated safely; the phone deletes an outbox row only once it has an answer for it.
     * Someone with no role in the school gets 403 `school.forbidden` for the whole push: the app keeps those rows and
     * shows them, sendable again if access returns. `cursor` is the school's attendance change number after this
     * push. It is not a pull cursor: other phones' changes below it may not have been pulled yet, so the app resumes
     * pulling only from the last pull's `cursor`.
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
