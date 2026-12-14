<?php

declare(strict_types=1);

use App\Modules\Attendance\EventOutcome;
use App\Modules\Attendance\Events\AttendanceBatchApplied;
use App\Modules\Attendance\Jobs\SendAbsenceAlert;
use App\Modules\Attendance\Jobs\SendPresentAfterAll;
use App\Modules\Attendance\Listeners\AlertAbsences;
use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AbsenceAlert;
use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\Models\AttendanceMarkEvent;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\Models\ChildLeaveRequest;
use App\Modules\Attendance\Queries\FinalisedMonths;
use App\Modules\Attendance\Support\DayNotices;
use App\Modules\Attendance\Sync\ApplyAcceptedLeave;
use App\Modules\School\Models\SchoolClosure;
use App\Modules\School\Models\Subject;
use App\Platform\Database\NotInTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AttendanceSync as S;
use Tests\Support\ChildLeaves as L;

/*
 * Behaviour of the offline sync that only a precise input shows (Stage 2 part 1, Phase B+C mutation wave): who is
 * counted in a push, what a session keeps, which queries a push or a pull makes, and the server's own leave event.
 */

/**
 * The SQL of the selects (and other statements) $work ran, in order.
 *
 * @return list<string>
 */
function attendanceStatements(Closure $work): array
{
    $sql = [];
    DB::listen(function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    $work();

    return $sql;
}

it('answers a session id sent twice in one push with the session the first one made', function (): void {
    $f = S::school();
    [$session, $event] = [S::id(), S::id()];

    $response = S::push($f['school'], $f['karma'], S::body(
        [S::morning($session, $f['a']), S::morning($session, $f['a'], '2026-05-05')],
        [S::mark($event, $session, $f['tashi'], 'absent')],
    ))->assertOk();

    expect($response->json('sessions'))->toBe([['client_id' => $session, 'id' => $session], ['client_id' => $session, 'id' => $session]])
        ->and(S::answer($response, $event)['outcome'])->toBe('applied')
        ->and(inSchool($f['school'], fn (): int => AttendanceSession::query()->count()))->toBe(1);
});

it('refuses a session of a section the school does not have, and stores nothing', function (): void {
    $f = S::school();
    $session = S::id();
    $event = S::id();
    $stray = [...S::morning($session, $f['a']), 'section_id' => S::id()];

    $response = S::push($f['school'], $f['karma'], S::body([$stray], [S::mark($event, $session, $f['tashi'], 'absent')]))->assertOk();

    expect($response->json('sessions'))->toBe([['client_id' => $session, 'id' => null]])
        ->and(S::answer($response, $event)['code'])->toBe('unknown_session')
        ->and(inSchool($f['school'], fn (): int => AttendanceSession::query()->count()))->toBe(0);
});

it('keeps the subject of a period session, and refuses a subject the school does not have', function (): void {
    $f = S::school();
    S::setting($f['school'], $f['deki'], 'attendance.period_attendance', true);
    $subject = inSchool($f['school'], fn (): Subject => Subject::factory()->create(['name' => 'English']));
    [$known, $unknown] = [S::id(), S::id()];

    $response = S::push($f['school'], $f['karma'], S::body([
        [...S::period($known, $f['a'], 2), 'subject_id' => $subject->id],
        [...S::period($unknown, $f['a'], 3), 'subject_id' => S::id()],
    ], []))->assertOk();

    expect($response->json('sessions'))->toBe([['client_id' => $known, 'id' => $known], ['client_id' => $unknown, 'id' => null]])
        ->and(inSchool($f['school'], fn (): ?string => AttendanceSession::query()->findOrFail($known)->subject_id))->toBe($subject->id)
        ->and(inSchool($f['school'], fn (): int => AttendanceSession::query()->count()))->toBe(1);
});

it('asks who takes each section\'s roll call, not the first section\'s answer for every section', function (): void {
    $f = S::school();
    [$mine, $notMine] = [S::id(), S::id()];

    // Karma takes section A's roll call, not B's: the answer for A is not reused for B on the same day.
    $response = S::push($f['school'], $f['karma'], S::body([S::morning($mine, $f['a']), S::morning($notMine, $f['b'])], []))->assertOk();

    expect($response->json('sessions'))->toBe([['client_id' => $mine, 'id' => $mine], ['client_id' => $notMine, 'id' => null]]);
});

it('reads whether a month is finalised once per month in a push', function (): void {
    $f = S::school();
    $counter = new class extends FinalisedMonths
    {
        public int $reads = 0;

        public function contains(CarbonImmutable $date): bool
        {
            $this->reads++;

            return false;
        }
    };
    app()->instance(FinalisedMonths::class, $counter);
    [$session, $e1, $e2, $e3] = [S::id(), S::id(), S::id(), S::id()];

    S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], [
        S::mark($e1, $session, $f['choki'], 'absent'),
        S::mark($e2, $session, $f['tashi'], 'absent'),
        S::mark($e3, $session, $f['zeko'], 'absent'),
    ]))->assertOk();

    expect($counter->reads)->toBe(1);
});

it('reads the marks of a push in one statement, however many students it names', function (): void {
    $f = S::school();
    [$session, $e1, $e2, $e3] = [S::id(), S::id(), S::id(), S::id()];
    $sql = attendanceStatements(fn () => S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], [
        S::mark($e1, $session, $f['choki'], 'absent'),
        S::mark($e2, $session, $f['tashi'], 'absent'),
        S::mark($e3, $session, $f['zeko'], 'absent'),
    ]))->assertOk());

    // The answers' marks: one select of attendance_marks for the whole push.
    $reads = array_filter($sql, fn (string $statement): bool => str_contains($statement, 'from "attendance_marks" where "session_id" in'));
    expect($reads)->toHaveCount(1);
});

it('reads the marks of a push once and not at all when every event was refused', function (): void {
    $f = S::school();
    $sql = attendanceStatements(fn () => S::push($f['school'], $f['karma'], S::body([], [S::mark(S::id(), S::id(), $f['tashi'], 'absent')]))->assertOk());

    $reads = array_filter($sql, fn (string $statement): bool => str_contains($statement, 'from "attendance_marks" where "session_id" in'));
    expect($reads)->toBe([]);
});

it('loads each section\'s class once in a pull', function (): void {
    $f = S::school();
    S::setting($f['school'], $f['deki'], 'attendance.period_attendance', true);

    $sql = attendanceStatements(fn () => S::pull($f['school'], $f['karma'])->assertOk()->assertJsonCount(2, 'sections'));

    $classReads = array_filter($sql, fn (string $statement): bool => str_contains($statement, 'select * from "classes" where'));
    expect($classReads)->toHaveCount(1);
});

it('looks back at most a year for the first day of the review window when no day is a school day', function (): void {
    $f = S::school();
    // Closed from the start of the year to the end: today and every day back to 1 March are not school days, nor is
    // any day before the year.
    inSchool($f['school'], fn () => SchoolClosure::factory()->create(['name' => 'Closed', 'first_day' => '2026-03-01', 'last_day' => '2026-12-15']));

    // 366 days before Wednesday 6 May 2026.
    expect(S::pull($f['school'], $f['karma'], 0)->assertOk()->json('review_window_from'))->toBe('2025-05-05');
});

it('breaks a tie between two events by their ids, whatever the letter case of either', function (): void {
    $f = S::school();
    [$session, $upper, $lower] = [S::id(), '0196A000-0000-7000-8000-00000000000B', '0196a000-0000-7000-8000-00000000000a'];
    [$upperTwo, $lowerTwo] = ['0196A000-0000-7000-8000-00000000000D', '0196a000-0000-7000-8000-00000000000c'];

    // All four are recorded at the same time. Tashi: the lower-case id "a" first, then "B": "b" is the greater id, so
    // "B" wins. Zeko: "D" first, then "c": "d" is the greater, so "D" stands.
    S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], [
        S::mark($lower, $session, $f['tashi'], 'absent'),
        S::mark($upper, $session, $f['tashi'], 'present'),
        S::mark($upperTwo, $session, $f['zeko'], 'absent'),
        S::mark($lowerTwo, $session, $f['zeko'], 'present'),
    ]))->assertOk();

    expect(S::markIn($f['school'], $session, $f['tashi'])->status)->toBe(MarkStatus::Present)
        ->and(S::markIn($f['school'], $session, $f['zeko'])->status)->toBe(MarkStatus::Absent);
});

it('records a new roll call\'s leave mark as the staff member who accepted the leave', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    $id = L::asked($f['school'], $parent, $f['choki'], L::body(S::TODAY, S::TODAY));
    L::answer($f['school'], $f['deki'], $id, true)->assertOk();

    $session = S::id();
    S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], []))->assertOk();

    $mark = S::markIn($f['school'], $session, $f['choki']);
    $event = S::eventOf($f['school'], (string) $mark->winning_event_id);
    expect($mark->status)->toBe(MarkStatus::Leave)
        ->and($event?->recorded_by_staff_id)->toBe($f['dekiStaff']->id);
});

it('makes the server\'s leave event with the id it was given and no period', function (): void {
    $at = CarbonImmutable::parse('2026-05-06 04:00:00', 'UTC');
    [$id, $session, $enrolment, $staff] = [S::id(), S::id(), S::id(), S::id()];

    $event = ApplyAcceptedLeave::serverEvent($id, $session, $enrolment, $staff, $at, null);

    expect($event->id)->toBe($id)
        ->and($event->status)->toBe(MarkStatus::Leave)
        ->and($event->outcome)->toBe(EventOutcome::Applied)
        ->and($event->device_id)->toBe(ApplyAcceptedLeave::SERVER_DEVICE)
        ->and($event->left_at_period)->toBeNull();
});

it('needs a transaction to apply an accepted leave', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    $id = L::asked($f['school'], $parent, $f['choki'], L::body(S::TODAY, S::TODAY));

    $outside = fn () => inSchool($f['school'], fn () => app(ApplyAcceptedLeave::class)->handle(ChildLeaveRequest::query()->findOrFail($id), $f['karmaStaff']->id));

    expect($outside)->toThrow(NotInTransaction::class, 'ApplyAcceptedLeave::handle()');
});

it('leaves an absent mark after the last day of the leave alone', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    $id = L::asked($f['school'], $parent, $f['choki'], L::body(S::TODAY, S::TODAY));

    // Friday's roll call has Choki absent; the leave was for Wednesday only, and is accepted on the Friday.
    Carbon::setTestNow('2026-05-08 04:00:00');
    $friday = S::id();
    S::push($f['school'], $f['karma'], S::body([S::morning($friday, $f['a'], '2026-05-08')], [S::mark(S::id(), $friday, $f['choki'], 'absent', '2026-05-08T03:55:00Z')], '2026-05-08T04:00:00Z'))->assertOk();
    L::answer($f['school'], $f['karma'], $id, true)->assertOk();

    expect(S::markIn($f['school'], $friday, $f['choki'])->status)->toBe(MarkStatus::Absent);
});

it('skips a day the office must review and still turns the later days to leave', function (): void {
    $f = S::school();
    Carbon::setTestNow('2026-04-29 04:00:00');
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    $id = L::asked($f['school'], $parent, $f['choki'], L::body('2026-04-29', S::TODAY));

    // Both roll calls reach the server today, Choki absent in each; then April is finalised, and the leave accepted.
    Carbon::setTestNow(S::NOW);
    [$april, $may] = [S::id(), S::id()];
    S::push($f['school'], $f['karma'], S::body(
        [S::morning($april, $f['a'], '2026-04-30'), S::morning($may, $f['a'])],
        [S::mark(S::id(), $april, $f['choki'], 'absent'), S::mark(S::id(), $may, $f['choki'], 'absent')],
    ))->assertOk();
    S::finalised(['2026-04']);
    L::answer($f['school'], $f['karma'], $id, true)->assertOk();

    expect(S::markIn($f['school'], $april, $f['choki'])->status)->toBe(MarkStatus::Absent)
        ->and(S::markIn($f['school'], $may, $f['choki'])->status)->toBe(MarkStatus::Leave);
});

it('turns an absent mark that no event set to leave, replacing nothing', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    $id = L::asked($f['school'], $parent, $f['choki'], L::body(S::TODAY, S::TODAY));
    $session = S::id();
    S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], []))->assertOk();
    inSchool($f['school'], fn () => S::markIn($f['school'], $session, $f['choki'])->forceFill(['status' => MarkStatus::Absent])->save());

    L::answer($f['school'], $f['karma'], $id, true)->assertOk();

    $mark = S::markIn($f['school'], $session, $f['choki']);
    $event = S::eventOf($f['school'], (string) $mark->winning_event_id);
    expect($mark->status)->toBe(MarkStatus::Leave)
        ->and($event?->replaced_event_id)->toBeNull()
        ->and(inSchool($f['school'], fn (): int => AttendanceMarkEvent::query()->count()))->toBe(1)
        ->and(inSchool($f['school'], fn (): int => AttendanceMark::query()->where('session_id', $session)->count()))->toBe(3);
});

it('alerts for today\'s morning absence after events it skips: yesterday\'s roll call and a period', function (): void {
    $f = S::school();
    S::setting($f['school'], $f['deki'], 'attendance.period_attendance', true);
    Queue::fake([SendAbsenceAlert::class, SendPresentAfterAll::class]);
    [$yesterday, $period, $today] = [S::id(), S::id(), S::id()];

    S::push($f['school'], $f['karma'], S::body(
        [S::morning($yesterday, $f['a'], '2026-05-05'), S::period($period, $f['a'], 2), S::morning($today, $f['a'])],
        [
            S::mark(S::id(), $yesterday, $f['tashi'], 'absent'),
            S::mark(S::id(), $period, $f['zeko'], 'absent'),
            S::mark(S::id(), $today, $f['choki'], 'absent'),
        ],
    ))->assertOk();

    Queue::assertPushed(SendAbsenceAlert::class, 1);
    Queue::assertPushed(SendAbsenceAlert::class, fn (SendAbsenceAlert $job): bool => $job->enrolmentId === $f['choki']->id);
});

it('skips an event id that is no stored event and goes on to the next', function (): void {
    $f = S::school();
    Event::fake([AttendanceBatchApplied::class]);
    $session = S::id();
    $event = S::id();
    S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], [S::mark($event, $session, $f['choki'], 'absent')]))->assertOk();
    Queue::fake([SendAbsenceAlert::class, SendPresentAfterAll::class]);

    inSchool($f['school'], fn () => app(AlertAbsences::class)->handle(new AttendanceBatchApplied([S::id(), $event])));

    Queue::assertPushed(SendAbsenceAlert::class, 1);
    Queue::assertPushed(SendAbsenceAlert::class, fn (SendAbsenceAlert $job): bool => $job->enrolmentId === $f['choki']->id);
});

it('queues the present-after-all note on the notifications queue', function (): void {
    $f = S::school();

    $job = inSchool($f['school'], fn (): SendPresentAfterAll => new SendPresentAfterAll(S::id(), S::TODAY));

    expect($job->queue)->toBe('notifications');
});

it('does nothing for a present-after-all note of a day with no morning mark', function (): void {
    $f = S::school();

    inSchool($f['school'], fn () => DB::transaction(fn () => (new SendPresentAfterAll(S::id(), S::TODAY))->handle(app(DayNotices::class))));

    expect(inSchool($f['school'], fn (): int => AbsenceAlert::query()->count()))->toBe(0);
});
