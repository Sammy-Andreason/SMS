<?php

declare(strict_types=1);

use App\Modules\Attendance\Actions\DecideHeldEvent;
use App\Modules\Attendance\EventOutcome;
use App\Modules\Attendance\Events\AttendanceBatchApplied;
use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AttendanceMarkEvent;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\ReviewDecision;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Models\Section;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use App\Platform\Identity\Models\User;
use App\Platform\Notifications\Models\InboxNotification;
use App\Platform\Sync\SyncCounter;
use App\Platform\Sync\SyncCounterRow;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Tests\Support\ActsInSchool;
use Tests\Support\AttendanceSync as S;

/**
 * Friday 24 April's sessions (more than the window back on 6 May), made on Monday 27 April with $marks, a list of
 * [enrolment, status, recorded at]; the clock is then back at S::NOW.
 *
 * @param  array{school: School, a: Section, karma: User}  $f  S::school()
 * @param  list<array{0: Enrolment, 1: string, 2: string}>  $marks
 * @return array{morning: string, period: string}
 */
function april24(array $f, array $marks = []): array
{
    [$morning, $period] = [S::id(), S::id()];
    Carbon::setTestNow('2026-04-27 04:00:00');
    $events = array_map(fn (array $m): array => S::mark(S::id(), $morning, $m[0], $m[1], $m[2]), $marks);
    S::push($f['school'], $f['karma'], S::body([S::morning($morning, $f['a'], '2026-04-24'), S::period($period, $f['a'], 2, '2026-04-24')], $events, '2026-04-27T04:00:00Z'))->assertOk();
    Carbon::setTestNow(S::NOW);

    return ['morning' => $morning, 'period' => $period];
}

/**
 * Pushes one late event (held) as Karma at S::NOW; returns its id.
 *
 * @param  array{school: School, karma: User}  $f  S::school()
 */
function heldEvent(array $f, string $sessionId, Enrolment $enrolment, string $status, string $recordedAt = '2026-04-24T03:00:00Z', ?int $leftAt = null): string
{
    $id = S::id();
    $response = S::push($f['school'], $f['karma'], S::body([], [S::mark($id, $sessionId, $enrolment, $status, $recordedAt, $leftAt)]))->assertOk();
    expect(S::answer($response, $id)['outcome'])->toBe('held_for_review');

    return $id;
}

/** DecideHeldEvent as $user, signed in at $school. */
function decide(School $school, User $user, string $eventId, ReviewDecision $decision): void
{
    Auth::forgetGuards();
    Auth::shouldUse('web');
    ActsInSchool::signedIn($school, $user);
    try {
        app(DecideHeldEvent::class)->handle(AttendanceMarkEvent::query()->findOrFail($eventId), $decision);
    } finally {
        ActsInSchool::none();
    }
}

it('applies an accepted held event that is the latest', function (): void {
    $f = S::school();
    $day = april24($f, [[$f['tashi'], 'absent', '2026-04-24T02:00:00Z']]);
    $held = heldEvent($f, $day['morning'], $f['tashi'], 'present');
    $before = S::markIn($f['school'], $day['morning'], $f['tashi']);
    Carbon::setTestNow('2026-05-06 05:00:00');

    decide($f['school'], $f['deki'], $held, ReviewDecision::Accepted);

    $mark = S::markOf($f['school'], $day['morning'], $f['tashi']);
    $event = S::eventOf($f['school'], $held);
    expect($mark?->status)->toBe(MarkStatus::Present)
        ->and($mark?->winning_event_id)->toBe($held)
        ->and($mark?->change_seq)->toBeGreaterThan($before->change_seq)
        ->and(inSchool($f['school'], fn () => SyncCounterRow::query()->value('value')))->toBe($mark?->change_seq)
        ->and($event?->outcome)->toBe(EventOutcome::HeldForReview)
        ->and($event?->review_decision)->toBe(ReviewDecision::Accepted)
        ->and($event?->reviewed_by_user_id)->toBe($f['deki']->id)
        ->and($event?->reviewed_at?->toIso8601ZuluString())->toBe('2026-05-06T05:00:00Z')
        ->and(inSchool($f['school'], fn () => AttendanceSession::query()->findOrFail($day['morning'])->present_count))->toBe(3);
});

it('recomputes present_count when an accepted held absence lands on a period session', function (): void {
    $f = S::school();
    $day = april24($f);
    $held = heldEvent($f, $day['period'], $f['tashi'], 'absent');
    expect(inSchool($f['school'], fn () => AttendanceSession::query()->findOrFail($day['period'])->present_count))->toBe(3)
        ->and(S::markOf($f['school'], $day['period'], $f['tashi']))->toBeNull();

    decide($f['school'], $f['deki'], $held, ReviewDecision::Accepted);

    expect(S::markOf($f['school'], $day['period'], $f['tashi'])?->status)->toBe(MarkStatus::Absent)
        ->and(S::markOf($f['school'], $day['period'], $f['tashi'])?->winning_event_id)->toBe($held)
        ->and(inSchool($f['school'], fn () => AttendanceSession::query()->findOrFail($day['period'])->present_count))->toBe(2);
});

it('keeps the mark when an accepted held event is older than the current winner', function (): void {
    $f = S::school();
    // The winner was recorded at 05:00 on 24 April; the held event at 03:00 that day.
    $day = april24($f, [[$f['tashi'], 'absent', '2026-04-24T05:00:00Z']]);
    $before = S::markOf($f['school'], $day['morning'], $f['tashi']);
    $held = heldEvent($f, $day['morning'], $f['tashi'], 'present', '2026-04-24T03:00:00Z');

    decide($f['school'], $f['deki'], $held, ReviewDecision::Accepted);

    $mark = S::markOf($f['school'], $day['morning'], $f['tashi']);
    expect($mark?->status)->toBe(MarkStatus::Absent)
        ->and($mark?->winning_event_id)->toBe($before?->winning_event_id)
        ->and($mark?->change_seq)->toBe($before?->change_seq)
        ->and(S::eventOf($f['school'], $held)?->review_decision)->toBe(ReviewDecision::Accepted);
});

it('declines a held event without changing the mark', function (): void {
    $f = S::school();
    $day = april24($f, [[$f['tashi'], 'absent', '2026-04-24T02:00:00Z']]);
    $held = heldEvent($f, $day['morning'], $f['tashi'], 'present');
    $state = S::state($f['school']);

    decide($f['school'], $f['deki'], $held, ReviewDecision::Declined);

    expect(S::state($f['school'])['marks'])->toBe($state['marks'])
        ->and(S::state($f['school'])['counter'])->toBe($state['counter'])
        ->and(S::eventOf($f['school'], $held)?->review_decision)->toBe(ReviewDecision::Declined)
        ->and(S::eventOf($f['school'], $held)?->reviewed_by_user_id)->toBe($f['deki']->id);
});

it('refuses deciding twice and refuses a facilitator', function (): void {
    $f = S::school();
    $day = april24($f, [[$f['tashi'], 'absent', '2026-04-24T02:00:00Z']]);
    $held = heldEvent($f, $day['morning'], $f['tashi'], 'present');

    expect(fn () => decide($f['school'], $f['karma'], $held, ReviewDecision::Accepted))->toThrow(AuthorizationException::class)
        ->and(S::eventOf($f['school'], $held)?->review_decision)->toBeNull();

    decide($f['school'], $f['deki'], $held, ReviewDecision::Declined);

    $refusal = null;
    try {
        decide($f['school'], $f['deki'], $held, ReviewDecision::Accepted);
    } catch (Problem $problem) {
        $refusal = $problem;
    }
    expect($refusal?->getStatusCode())->toBe(409)
        ->and($refusal?->problemCode)->toBe(ProblemCodes::ATTENDANCE_HELD_EVENT_DECIDED)
        ->and(S::eventOf($f['school'], $held)?->review_decision)->toBe(ReviewDecision::Declined)
        ->and(S::markOf($f['school'], $day['morning'], $f['tashi'])?->status)->toBe(MarkStatus::Absent);

    // An event that was never held is not one to decide.
    $applied = S::markIn($f['school'], $day['morning'], $f['tashi'])->winning_event_id ?? '';
    $state = S::state($f['school']);
    $neverHeld = null;
    try {
        decide($f['school'], $f['deki'], $applied, ReviewDecision::Accepted);
    } catch (Problem $problem) {
        $neverHeld = $problem;
    }
    expect($neverHeld?->getStatusCode())->toBe(409)
        ->and($neverHeld?->problemCode)->toBe(ProblemCodes::ATTENDANCE_HELD_EVENT_DECIDED)
        ->and(S::eventOf($f['school'], $applied)?->review_decision)->toBeNull()
        ->and(S::state($f['school']))->toBe($state);
});

it('sends no absence alert when a held absence is accepted', function (): void {
    $f = S::school();
    $day = april24($f);
    $held = heldEvent($f, $day['morning'], $f['zeko'], 'absent');
    Event::fake([AttendanceBatchApplied::class]);

    decide($f['school'], $f['deki'], $held, ReviewDecision::Accepted);

    expect(S::markOf($f['school'], $day['morning'], $f['zeko'])?->status)->toBe(MarkStatus::Absent)
        ->and(inSchool($f['school'], fn () => InboxNotification::query()->count()))->toBe(0)
        ->and(fakePush()->sent())->toBe([]);
    Event::assertNotDispatched(AttendanceBatchApplied::class);
});

it('takes the attendance counter lock before it reads the held event', function (): void {
    $f = S::school();
    $day = april24($f);
    $held = heldEvent($f, $day['morning'], $f['tashi'], 'absent');

    $locks = lockingSelects(fn () => decide($f['school'], $f['deki'], $held, ReviewDecision::Declined));

    expect($locks[0] ?? null)->toBe(SyncCounter::LOCK);
});
