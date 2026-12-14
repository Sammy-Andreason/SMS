<?php

declare(strict_types=1);

use App\Modules\Attendance\EventOutcome;
use App\Modules\Attendance\Events\AttendanceBatchApplied;
use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\Models\AttendanceMarkEvent;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\RejectionCode;
use App\Modules\Attendance\Sync\ApplySyncBatch;
use App\Modules\Attendance\Sync\SyncBatch;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Staff;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\SchoolClosure;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Sync\SyncCounter;
use App\Platform\Sync\SyncCounterRow;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\AttendanceSync as S;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

it('creates a morning session with a present mark for every rostered student and applies the absent events', function (): void {
    Event::fake([AttendanceBatchApplied::class]);
    $f = S::school();
    $session = S::id();
    $absent = S::id();

    $response = S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], [S::mark($absent, $session, $f['tashi'], 'absent')]))
        ->assertOk();

    expect($response->json())->toBe([
        'sessions' => [['client_id' => $session, 'id' => $session]],
        'events' => [['id' => $absent, 'outcome' => 'applied', 'code' => null, 'mark' => ['status' => 'absent', 'left_at_period' => null]]],
        // Three default marks, then the absence: the fourth change.
        'cursor' => '4',
    ]);

    inSchool($f['school'], function () use ($f, $session, $absent): void {
        $row = AttendanceSession::query()->findOrFail($session);
        expect($row->attendance_date->toDateString())->toBe(S::TODAY)
            ->and($row->taken_by_staff_id)->toBe($f['karmaStaff']->id)
            ->and($row->academic_year_id)->toBe($f['year']->id)
            ->and($row->roster_count)->toBe(3)
            ->and($row->present_count)->toBe(2);

        $marks = AttendanceMark::query()->where('session_id', $session)->get();
        $mark = fn (Enrolment $enrolment): AttendanceMark => $marks->firstOrFail('enrolment_id', $enrolment->id);
        expect($marks)->toHaveCount(3)
            ->and($mark($f['choki'])->status)->toBe(MarkStatus::Present)
            ->and($mark($f['choki'])->winning_event_id)->toBeNull()
            ->and($mark($f['zeko'])->status)->toBe(MarkStatus::Present)
            ->and($mark($f['tashi'])->status)->toBe(MarkStatus::Absent)
            ->and($mark($f['tashi'])->winning_event_id)->toBe($absent)
            ->and($mark($f['tashi'])->change_seq)->toBe(4)
            ->and($marks->pluck('change_seq')->sort()->values()->all())->toBe([1, 3, 4]);

        $event = AttendanceMarkEvent::query()->findOrFail($absent);
        expect($event->outcome)->toBe(EventOutcome::Applied)
            ->and($event->recorded_by_staff_id)->toBe($f['karmaStaff']->id)
            ->and($event->device_id)->toBe('0196a000-0000-7000-8000-000000000001')
            ->and($event->replaced_event_id)->toBeNull()
            ->and($event->superseded_by_event_id)->toBeNull()
            ->and($event->effective_recorded_at->toIso8601ZuluString())->toBe('2026-05-06T03:55:00Z')
            ->and($event->received_at->toIso8601ZuluString())->toBe('2026-05-06T04:00:00Z');
    });

    Event::assertDispatchedTimes(AttendanceBatchApplied::class, 1);
    Event::assertDispatched(AttendanceBatchApplied::class, fn (AttendanceBatchApplied $e): bool => $e->eventIds === [$absent]);
});

it('takes the counter lock before it looks for a session', function (): void {
    $f = S::school();
    $session = S::id();

    $locks = lockingSelects(fn () => S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], []))->assertOk());

    expect($locks[0] ?? null)->toBe(SyncCounter::LOCK);
});

it('answers the canonical session id when two phones create the same morning session', function (): void {
    $f = S::school();
    [$first, $second] = [S::id(), S::id()];
    [$tashi, $zeko] = [S::id(), S::id()];

    S::push($f['school'], $f['karma'], S::body([S::morning($first, $f['a'])], [S::mark($tashi, $first, $f['tashi'], 'absent')]))->assertOk();
    $response = S::push($f['school'], $f['deki'], S::body([S::morning($second, $f['a'])], [S::mark($zeko, $second, $f['zeko'], 'absent')]))->assertOk();

    expect($response->json('sessions'))->toBe([['client_id' => $second, 'id' => $first]])
        ->and(S::answer($response, $zeko)['outcome'])->toBe('applied');

    inSchool($f['school'], function () use ($first, $zeko, $f): void {
        expect(AttendanceSession::query()->pluck('id')->all())->toBe([$first])
            ->and(AttendanceMark::query()->count())->toBe(3)
            ->and(AttendanceMarkEvent::query()->findOrFail($zeko)->session_id)->toBe($first)
            // The session keeps the first phone's taker.
            ->and(AttendanceSession::query()->findOrFail($first)->taken_by_staff_id)->toBe($f['karmaStaff']->id)
            ->and(AttendanceSession::query()->findOrFail($first)->present_count)->toBe(1);
    });

    // A later push names the canonical id alone (the phone rewrote its reference).
    $late = S::id();
    $again = S::push($f['school'], $f['karma'], S::body([], [S::mark($late, $first, $f['choki'], 'absent')]))->assertOk();
    expect(S::answer($again, $late)['outcome'])->toBe('applied');
});

/*
 * The same, on two real connections: the other phone's batch has made the session and holds the counter, not yet
 * committed. This push waits for it (the counter is locked before any session is looked for), then finds that
 * session and answers its id, rather than failing on the natural key.
 */
it('waits for another phone making the same morning session, then answers its id', function (): void {
    $school = null;
    $user = null;
    $holder = null;

    try {
        RaceConnection::open();
        Carbon::setTestNow(S::NOW);
        $school = School::factory()->create();
        $user = User::factory()->create();
        app(CurrentSchool::class)->set($school);
        $staff = Staff::factory()->create(['name' => 'Deki']);
        $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
        $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);
        $a = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $five->id, 'name' => 'A']);
        // The principal, signed in (ApplySyncBatch reads the request's access).
        Auth::guard('web')->setUser($user);
        Auth::shouldUse('web');
        app()->instance(AccessContext::class, new AccessContext($user->id, [Role::Principal], $staff->id, [], null, app(PermissionRegistry::class)));

        $theirs = (string) Str::uuid7();
        $holder = RaceHolder::start('attendance_session_race_holder', <<<'PHP'
            $pdo->prepare($c['insert'])->execute([$c['counter'], $c['school'], 'attendance']);
            $pdo->prepare($c['lock'])->execute([$c['school'], 'attendance']);
            $pdo->prepare("insert into attendance_sessions (id, school_id, academic_year_id, section_id, attendance_date, kind, period_no, taken_by_staff_id, roster_count, present_count, completed_at, created_at, updated_at) values (?, ?, ?, ?, '2026-05-06', 'morning', null, ?, 0, 0, now(), now(), now())")
                ->execute([$c['session'], $c['school'], $c['year'], $c['section'], $c['staff']]);
            echo 'made';
            PHP, [
            'school' => $school->id, 'counter' => (string) Str::uuid7(), 'insert' => SyncCounter::INSERT, 'lock' => SyncCounter::LOCK,
            'session' => $theirs, 'year' => $year->id, 'section' => $a->id, 'staff' => $staff->id,
        ]);

        $mine = (string) Str::uuid7();
        $started = microtime(true);
        $result = app(ApplySyncBatch::class)->handle(new SyncBatch('0196a000-0000-7000-8000-000000000001', CarbonImmutable::parse('2026-05-06T04:00:00Z'), [
            ['id' => $mine, 'section_id' => $a->id, 'date' => S::TODAY, 'kind' => 'morning', 'period_no' => null, 'subject_id' => null],
        ], []));
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('made')
            ->and($result->resource['sessions'])->toBe([['client_id' => $mine, 'id' => $theirs]])
            ->and($waited)->toBeGreaterThan(0.3)
            ->and(AttendanceSession::query()->count())->toBe(1);
    } finally {
        $holder?->close();
        app()->forgetInstance(AccessContext::class);
        RaceConnection::close($school, function (): void {
            AttendanceSession::query()->get()->each(fn (AttendanceSession $s) => $s->delete());
            Section::query()->get()->each(fn (Section $s) => $s->delete());
            SchoolClass::query()->get()->each(fn (SchoolClass $s) => $s->delete());
            AcademicYear::query()->get()->each(fn (AcademicYear $s) => $s->delete());
            Staff::query()->get()->each(fn (Staff $s) => $s->delete());
            SyncCounterRow::query()->get()->each(fn (SyncCounterRow $row) => $row->delete());
        });
        $user?->delete();
    }
});

it('keeps the later-recorded mark and stores the loser as superseded with a pointer', function (): void {
    $f = S::school();
    $session = S::id();
    [$right, $slow, $fast] = [S::id(), S::id(), S::id()];

    // A phone with a right clock: Tashi present at 09:50 (03:50 UTC).
    S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], [S::mark($right, $session, $f['tashi'], 'present', '2026-05-06T03:50:00Z')]))->assertOk();

    // The principal's phone, three hours slow: absent at its 00:58, sent at its 01:00, received at 04:00 UTC: 03:58.
    $slowAnswer = S::push($f['school'], $f['deki'], S::body([S::morning(S::id(), $f['a'])], [S::mark($slow, $session, $f['tashi'], 'absent', '2026-05-06T00:58:00Z')], '2026-05-06T01:00:00Z'))->assertOk();
    expect(S::answer($slowAnswer, $slow))->toBe(['id' => $slow, 'outcome' => 'applied', 'code' => null, 'mark' => ['status' => 'absent', 'left_at_period' => null]]);

    // A third phone, three hours fast, received a minute later: present at its 06:55, sent at its 07:00: 03:56.
    Carbon::setTestNow('2026-05-06 04:01:00');
    $fastAnswer = S::push($f['school'], $f['karma'], S::body([], [S::mark($fast, $session, $f['tashi'], 'present', '2026-05-06T06:56:00Z')], '2026-05-06T07:01:00Z'))->assertOk();
    expect(S::answer($fastAnswer, $fast))->toBe(['id' => $fast, 'outcome' => 'superseded', 'code' => null, 'mark' => ['status' => 'absent', 'left_at_period' => null]]);

    inSchool($f['school'], function () use ($session, $right, $slow, $fast, $f): void {
        $events = fn (string $id): AttendanceMarkEvent => AttendanceMarkEvent::query()->findOrFail($id);
        expect($events($right)->outcome)->toBe(EventOutcome::Applied)
            ->and($events($slow)->outcome)->toBe(EventOutcome::Applied)
            ->and($events($slow)->replaced_event_id)->toBe($right)
            ->and($events($slow)->effective_recorded_at->toIso8601ZuluString())->toBe('2026-05-06T03:58:00Z')
            ->and($events($fast)->outcome)->toBe(EventOutcome::Superseded)
            ->and($events($fast)->superseded_by_event_id)->toBe($slow)
            ->and($events($fast)->replaced_event_id)->toBeNull()
            ->and($events($fast)->effective_recorded_at->toIso8601ZuluString())->toBe('2026-05-06T03:56:00Z');

        $mark = AttendanceMark::query()->where('session_id', $session)->where('enrolment_id', $f['tashi']->id)->firstOrFail();
        expect($mark->status)->toBe(MarkStatus::Absent)->and($mark->winning_event_id)->toBe($slow);
    });
});

it('rejects an event for a section the facilitator does not take roll call for, and stores nothing', function (): void {
    $f = S::school();
    $session = S::id();
    $event = S::id();

    // Pema is section B's class facilitator, not A's.
    $response = S::push($f['school'], $f['pema'], S::body([S::morning($session, $f['a'])], [S::mark($event, $session, $f['tashi'], 'absent')]))->assertOk();

    expect($response->json())->toBe([
        'sessions' => [['client_id' => $session, 'id' => null]],
        'events' => [['id' => $event, 'outcome' => 'rejected', 'code' => 'not_your_section', 'mark' => null]],
        'cursor' => '0',
    ]);
    inSchool($f['school'], fn () => expect(AttendanceSession::query()->count())->toBe(0)
        ->and(AttendanceMark::query()->count())->toBe(0)
        ->and(AttendanceMarkEvent::query()->count())->toBe(0));

    // Once Karma has made it, Pema's event on it is still refused.
    S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], []))->assertOk();
    $again = S::push($f['school'], $f['pema'], S::body([], [S::mark($event, $session, $f['tashi'], 'absent')]))->assertOk();
    expect(S::answer($again, $event))->toBe(['id' => $event, 'outcome' => 'rejected', 'code' => 'not_your_section', 'mark' => null])
        ->and(S::markOf($f['school'], $session, $f['tashi'])?->status)->toBe(MarkStatus::Present)
        ->and(S::eventOf($f['school'], $event))->toBeNull();

    // An unknown session.
    $stray = S::id();
    $unknown = S::push($f['school'], $f['karma'], S::body([], [S::mark($stray, S::id(), $f['tashi'], 'absent')]))->assertOk();
    expect(S::answer($unknown, $stray)['code'])->toBe('unknown_session');
});

it('accepts a roll call from the principal holding attendance.roll_call.any', function (): void {
    $f = S::school();
    $pupil = inSchool($f['school'], fn () => S::placed($f['b'], 'Dorji', 1, '2026-03-01'));
    $session = S::id();
    $event = S::id();

    $response = S::push($f['school'], $f['deki'], S::body([S::morning($session, $f['b'])], [S::mark($event, $session, $pupil, 'absent')]))->assertOk();

    expect(S::answer($response, $event)['outcome'])->toBe('applied')
        ->and($response->json('sessions'))->toBe([['client_id' => $session, 'id' => $session]])
        ->and(inSchool($f['school'], fn () => AttendanceSession::query()->findOrFail($session)->taken_by_staff_id))->toBe($f['dekiStaff']->id);
});

it('rejects an enrolment not placed in the section on the session date', function (): void {
    $f = S::school();
    // Moved from A to B on 6 May.
    $moved = inSchool($f['school'], function () use ($f) {
        $moved = S::placed($f['a'], 'Moved', 4, '2026-03-01', '2026-05-05');
        EnrolmentPlacement::factory()->create(['enrolment_id' => $moved->id, 'section_id' => $f['b']->id, 'starts_on' => '2026-05-06']);

        return $moved;
    });
    [$today, $yesterday] = [S::id(), S::id()];
    [$movedToday, $movedYesterday, $nobody] = [S::id(), S::id(), S::id()];

    $response = S::push($f['school'], $f['karma'], S::body(
        [S::morning($today, $f['a']), S::morning($yesterday, $f['a'], '2026-05-05')],
        [
            S::mark($movedToday, $today, $moved, 'absent'),
            S::mark($movedYesterday, $yesterday, $moved, 'absent', '2026-05-05T03:55:00Z'),
            S::mark($nobody, $today, '0196a000-0000-7000-8000-00000000dead', 'absent'),
        ],
    ))->assertOk();

    expect(S::answer($response, $movedToday))->toBe(['id' => $movedToday, 'outcome' => 'rejected', 'code' => 'enrolment_not_in_section', 'mark' => null])
        ->and(S::answer($response, $nobody)['code'])->toBe('enrolment_not_in_section')
        // Placed in A on 5 May: that day's mark lands, on that day's session (Review Focus 1 and 3).
        ->and(S::answer($response, $movedYesterday)['outcome'])->toBe('applied');

    inSchool($f['school'], function () use ($today, $yesterday, $moved): void {
        expect(AttendanceMark::query()->where('session_id', $today)->count())->toBe(3)
            ->and(AttendanceMark::query()->where('session_id', $yesterday)->count())->toBe(4)
            ->and(AttendanceSession::query()->findOrFail($yesterday)->attendance_date->toDateString())->toBe('2026-05-05')
            ->and(AttendanceMark::query()->where('session_id', $yesterday)->where('enrolment_id', $moved->id)->value('status'))->toBe(MarkStatus::Absent);
    });
});

it('rejects a non-school day, a future date, and period events while period attendance is off', function (): void {
    $f = S::school();
    inSchool($f['school'], fn () => SchoolClosure::factory()->create(['name' => 'Holiday', 'first_day' => '2026-05-01', 'last_day' => '2026-05-01']));
    [$sunday, $holiday, $tomorrow, $period] = [S::id(), S::id(), S::id(), S::id()];
    [$e1, $e2, $e3, $e4] = [S::id(), S::id(), S::id(), S::id()];

    S::setting($f['school'], $f['deki'], 'attendance.period_attendance', false);
    $response = S::push($f['school'], $f['karma'], S::body(
        [S::morning($sunday, $f['a'], '2026-05-03'), S::morning($holiday, $f['a'], '2026-05-01'), S::morning($tomorrow, $f['a'], '2026-05-07'), S::period($period, $f['a'], 2)],
        [
            S::mark($e1, $sunday, $f['tashi'], 'absent'),
            S::mark($e2, $holiday, $f['tashi'], 'absent'),
            S::mark($e3, $tomorrow, $f['tashi'], 'absent'),
            S::mark($e4, $period, $f['tashi'], 'absent'),
        ],
    ))->assertOk();

    expect(S::byEvent(S::json($response), 'code'))->toBe([
        $e1 => 'not_a_school_day', $e2 => 'not_a_school_day', $e3 => 'future_date', $e4 => 'period_attendance_off',
    ])
        ->and(S::sessionIds(S::json($response)))->toBe([null, null, null, null])
        ->and(inSchool($f['school'], fn () => AttendanceSession::query()->count()))->toBe(0);

    // A status the session kind does not take.
    S::setting($f['school'], $f['deki'], 'attendance.period_attendance', true);
    $morning = S::id();
    [$leftEarly, $leftAt, $leave, $wrongPeriod, $noPeriod, $fine] = [S::id(), S::id(), S::id(), S::id(), S::id(), S::id()];
    $statuses = S::push($f['school'], $f['karma'], S::body(
        [S::morning($morning, $f['a']), S::period($period, $f['a'], 2)],
        [
            S::mark($leftEarly, $morning, $f['tashi'], 'left_early', leftAt: 2),
            S::mark($leftAt, $morning, $f['tashi'], 'absent', leftAt: 2),
            S::mark($leave, $period, $f['tashi'], 'leave'),
            S::mark($wrongPeriod, $period, $f['tashi'], 'left_early', leftAt: 3),
            S::mark($noPeriod, $period, $f['tashi'], 'left_early'),
            S::mark($fine, $period, $f['tashi'], 'left_early', leftAt: 2),
        ],
    ))->assertOk();
    expect(S::byEvent(S::json($statuses), 'code'))->toBe([
        $leftEarly => 'status_not_allowed', $leftAt => 'status_not_allowed', $leave => 'status_not_allowed',
        $wrongPeriod => 'status_not_allowed', $noPeriod => 'status_not_allowed', $fine => null,
    ]);
});

it('holds a late event and leaves the mark alone', function (): void {
    $f = S::school();
    // Friday 24 April: eight school days before Wednesday 6 May; Monday 27 April: seven (the window).
    [$april24, $april27] = [S::id(), S::id()];
    Carbon::setTestNow('2026-04-27 04:00:00');
    S::push($f['school'], $f['karma'], S::body([S::morning($april24, $f['a'], '2026-04-24'), S::morning($april27, $f['a'], '2026-04-27')], [
        S::mark(S::id(), $april24, $f['tashi'], 'absent', '2026-04-24T03:55:00Z'),
    ], '2026-04-27T04:00:00Z'))->assertOk();

    Carbon::setTestNow(S::NOW);
    [$late, $inWindow] = [S::id(), S::id()];
    $response = S::push($f['school'], $f['karma'], S::body([], [
        S::mark($late, $april24, $f['tashi'], 'present'),
        S::mark($inWindow, $april27, $f['tashi'], 'absent'),
    ]))->assertOk();

    expect(S::answer($response, $late))->toBe(['id' => $late, 'outcome' => 'held_for_review', 'code' => null, 'mark' => ['status' => 'absent', 'left_at_period' => null]])
        ->and(S::answer($response, $inWindow)['outcome'])->toBe('applied')
        ->and(S::markOf($f['school'], $april24, $f['tashi'])?->status)->toBe(MarkStatus::Absent);

    $held = S::eventOf($f['school'], $late);
    expect($held?->outcome)->toBe(EventOutcome::HeldForReview)
        ->and($held?->replaced_event_id)->toBeNull()
        ->and($held?->superseded_by_event_id)->toBeNull()
        ->and($held?->review_decision)->toBeNull();

    // A later event on that session, existing before this push, is still held (S160 leaves it as it was).
    $later = S::id();
    $again = S::push($f['school'], $f['deki'], S::body([S::morning(S::id(), $f['a'], '2026-04-24')], [S::mark($later, $april24, $f['zeko'], 'absent', '2026-04-24T03:56:00Z')]))->assertOk();
    expect(S::answer($again, $later)['outcome'])->toBe('held_for_review')
        ->and(S::markOf($f['school'], $april24, $f['zeko'])?->status)->toBe(MarkStatus::Present);
});

it('applies a late first roll call in an open month and holds nothing (S160)', function (): void {
    $f = S::school();
    // Thursday 23 April, nine school days back, never synced: the session is made in this push.
    [$april23, $absent, $leave] = [S::id(), S::id(), S::id()];
    $response = S::push($f['school'], $f['karma'], S::body([S::morning($april23, $f['a'], '2026-04-23')], [
        S::mark($absent, $april23, $f['zeko'], 'absent', '2026-04-23T03:55:00Z'),
        S::mark($leave, $april23, $f['tashi'], 'leave', '2026-04-23T03:56:00Z'),
    ]))->assertOk();

    expect(S::byEvent(S::json($response), 'outcome'))->toBe([$absent => 'applied', $leave => 'applied'])
        ->and(S::markOf($f['school'], $april23, $f['zeko'])?->status)->toBe(MarkStatus::Absent)
        ->and(S::markOf($f['school'], $april23, $f['tashi'])?->status)->toBe(MarkStatus::Leave)
        ->and(S::markOf($f['school'], $april23, $f['choki'])?->status)->toBe(MarkStatus::Present)
        ->and(inSchool($f['school'], fn () => AttendanceSession::query()->findOrFail($april23)->present_count))->toBe(1);

    // Sent again: answered from the store, nothing held, nothing changed.
    $state = S::state($f['school']);
    $replay = S::push($f['school'], $f['karma'], S::body([S::morning($april23, $f['a'], '2026-04-23')], [
        S::mark($absent, $april23, $f['zeko'], 'absent', '2026-04-23T03:55:00Z'),
    ]))->assertOk();
    expect(S::byEvent(S::json($replay), 'outcome'))->toBe([$absent => 'applied'])
        ->and(S::state($f['school']))->toBe($state);
});

it('makes no session in a finalised month: its events answer month_finalised and nothing is stored (S260)', function (): void {
    $f = S::school();
    S::finalised(['2026-04']);
    [$april23, $april30, $period, $may5] = [S::id(), S::id(), S::id(), S::id()];
    [$late, $recent, $third, $open] = [S::id(), S::id(), S::id(), S::id()];

    $response = S::push($f['school'], $f['karma'], S::body(
        [S::morning($april23, $f['a'], '2026-04-23'), S::morning($april30, $f['a'], '2026-04-30'), S::period($period, $f['a'], 3, '2026-04-30'), S::morning($may5, $f['a'], '2026-05-05')],
        [
            S::mark($late, $april23, $f['zeko'], 'absent', '2026-04-23T03:55:00Z'),
            S::mark($recent, $april30, $f['zeko'], 'absent', '2026-04-30T03:55:00Z'),
            S::mark($third, $period, $f['zeko'], 'absent', '2026-04-30T05:55:00Z'),
            S::mark($open, $may5, $f['zeko'], 'absent', '2026-05-05T03:55:00Z'),
        ],
    ))->assertOk();

    expect(S::byEvent(S::json($response), 'outcome'))->toBe([$late => 'rejected', $recent => 'rejected', $third => 'rejected', $open => 'applied'])
        ->and(S::byEvent(S::json($response), 'code'))->toBe([$late => 'month_finalised', $recent => 'month_finalised', $third => 'month_finalised', $open => null])
        ->and(S::sessionIds(S::json($response)))->toBe([null, null, null, $may5])
        ->and(inSchool($f['school'], fn (): array => AttendanceSession::query()->pluck('id')->all()))->toBe([$may5])
        ->and(inSchool($f['school'], fn (): int => AttendanceMarkEvent::query()->whereIn('id', [$late, $recent, $third])->count()))->toBe(0)
        ->and(S::markOf($f['school'], $may5, $f['zeko'])?->status)->toBe(MarkStatus::Absent);
});

it('still holds an event on a session made before its month was finalised (S260)', function (): void {
    $f = S::school();
    $april30 = S::id();
    S::push($f['school'], $f['karma'], S::body([S::morning($april30, $f['a'], '2026-04-30')], []))->assertOk();

    S::finalised(['2026-04']);
    $late = S::id();
    $response = S::push($f['school'], $f['karma'], S::body([S::morning(S::id(), $f['a'], '2026-04-30')], [S::mark($late, $april30, $f['zeko'], 'absent', '2026-04-30T03:55:00Z')]))->assertOk();

    expect(S::answer($response, $late)['outcome'])->toBe('held_for_review')
        ->and(S::sessionIds(S::json($response)))->toBe([$april30])
        ->and(S::markOf($f['school'], $april30, $f['zeko'])?->status)->toBe(MarkStatus::Present);
});

it('makes no session for a day outside its section\'s academic year (M7)', function (): void {
    $f = S::school();
    // Friday 12 December 2025: a school day of last year, before section A (this year's) existed.
    inSchool($f['school'], fn () => AcademicYear::factory()->create(['name' => '2025', 'starts_on' => '2025-03-01', 'ends_on' => '2025-12-15']));
    [$before, $event] = [S::id(), S::id()];
    $response = S::push($f['school'], $f['karma'], S::body([S::morning($before, $f['a'], '2025-12-12')], [S::mark($event, $before, $f['zeko'], 'absent', '2025-12-12T03:55:00Z')]))->assertOk();

    expect(S::answer($response, $event)['code'])->toBe('not_a_school_day')
        ->and(S::sessionIds(S::json($response)))->toBe([null])
        ->and(inSchool($f['school'], fn (): int => AttendanceSession::query()->count()))->toBe(0);
});

it('keeps a left-early student present for the day', function (): void {
    $f = S::school();
    [$morning, $third] = [S::id(), S::id()];
    $left = S::id();

    $response = S::push($f['school'], $f['karma'], S::body(
        [S::morning($morning, $f['a']), S::period($third, $f['a'], 3)],
        [S::mark($left, $third, $f['tashi'], 'left_early', leftAt: 3)],
    ))->assertOk();

    expect(S::answer($response, $left))->toBe(['id' => $left, 'outcome' => 'applied', 'code' => null, 'mark' => ['status' => 'left_early', 'left_at_period' => 3]])
        ->and(S::markOf($f['school'], $morning, $f['tashi'])?->status)->toBe(MarkStatus::Present);

    inSchool($f['school'], function () use ($third): void {
        $period = AttendanceSession::query()->findOrFail($third);
        // A period session holds only its exceptions.
        expect(AttendanceMark::query()->where('session_id', $third)->count())->toBe(1)
            ->and($period->roster_count)->toBe(3)
            ->and($period->present_count)->toBe(2);
    });

    // Marked back present: the count returns.
    $back = S::id();
    S::push($f['school'], $f['karma'], S::body([], [S::mark($back, $third, $f['tashi'], 'present', '2026-05-06T03:59:00Z')]))->assertOk();
    expect(inSchool($f['school'], fn () => AttendanceSession::query()->findOrFail($third)->present_count))->toBe(3);
});

it('recounts a session once per push, one audit row for its head count however many marks changed (B2-m3)', function (): void {
    $f = S::school();
    $session = S::id();
    S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], []))->assertOk();
    $updates = fn (): int => inSchool($f['school'], fn (): int => AuditEvent::query()->where('action', 'attendance.session.updated')->where('subject_id', $session)->count());

    S::push($f['school'], $f['karma'], S::body([], [
        S::mark(S::id(), $session, $f['choki'], 'absent'),
        S::mark(S::id(), $session, $f['tashi'], 'absent'),
        S::mark(S::id(), $session, $f['zeko'], 'leave'),
    ]))->assertOk();

    expect($updates())->toBe(1)
        ->and(inSchool($f['school'], fn (): int => AttendanceSession::query()->findOrFail($session)->present_count))->toBe(0)
        ->and(inSchool($f['school'], fn () => AuditEvent::query()->where('action', 'attendance.session.updated')->where('subject_id', $session)->firstOrFail()->after))->toBe(['present_count' => 0]);

    // Made and marked in one push: the session's created row, then one update.
    $pupils = inSchool($f['school'], fn (): array => [S::placed($f['b'], 'Dorji', 1, '2026-03-01'), S::placed($f['b'], 'Sonam', 2, '2026-03-01')]);
    $fresh = S::id();
    S::push($f['school'], $f['deki'], S::body([S::morning($fresh, $f['b'], '2026-05-05')], [
        S::mark(S::id(), $fresh, $pupils[0], 'absent', '2026-05-05T03:55:00Z'),
        S::mark(S::id(), $fresh, $pupils[1], 'absent', '2026-05-05T03:55:00Z'),
    ]))->assertOk();
    expect(inSchool($f['school'], fn (): int => AuditEvent::query()->where('action', 'attendance.session.updated')->where('subject_id', $fresh)->count()))->toBe(1);
});

it('counts a student placed after the roll call was made, by a back-dated placement, in its roster (B2-m10)', function (): void {
    $f = S::school();
    $session = S::id();
    S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], []))->assertOk();
    // Placed in A from 1 May, recorded after the roll call.
    $late = inSchool($f['school'], fn (): Enrolment => S::placed($f['a'], 'Pelden', 4, '2026-05-01'));
    $event = S::id();

    $response = S::push($f['school'], $f['karma'], S::body([], [S::mark($event, $session, $late, 'absent')]))->assertOk();

    expect(S::answer($response, $event)['outcome'])->toBe('applied');
    inSchool($f['school'], function () use ($session): void {
        $row = AttendanceSession::query()->findOrFail($session);
        expect(AttendanceMark::query()->where('session_id', $session)->count())->toBe(4)
            ->and($row->roster_count)->toBe(4)
            ->and($row->present_count)->toBe(3);
    });
});

it('answers 403 school.forbidden to someone removed from the school', function (): void {
    $f = S::school();
    inSchool($f['school'], function () use ($f): void {
        $f['karmaStaff']->archived_at = now();
        $f['karmaStaff']->save();
    });
    $session = S::id();

    S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], [S::mark(S::id(), $session, $f['tashi'], 'absent')]))
        ->assertForbidden()
        ->assertJsonPath('code', 'school.forbidden');
    expect(inSchool($f['school'], fn () => AttendanceSession::query()->count()))->toBe(0);
});

/**
 * ApplySyncBatch run directly at $school as $user, with an access holding only $granted, as staff $staffId.
 *
 * @param  list<string>  $granted
 * @param  list<array<string, mixed>>  $sessions
 * @param  list<array<string, mixed>>  $events
 * @return array<string, mixed>
 */
function pushAs(School $school, User $user, ?string $staffId, array $granted, array $sessions, array $events): array
{
    Auth::forgetGuards();
    Auth::shouldUse('web');
    Auth::guard('web')->setUser($user);
    app(CurrentSchool::class)->set($school);
    app()->instance(AccessContext::class, new AccessContext($user->id, [], $staffId, [], null, app(PermissionRegistry::class), $granted, $staffId !== null));

    try {
        $events = array_map(fn (array $e): array => [...$e, 'recorded_at_device' => CarbonImmutable::parse(is_string($e['recorded_at_device'] ?? null) ? $e['recorded_at_device'] : '')], $events);
        /** @var list<array{id: string, section_id: string, date: string, kind: string, period_no: int|null, subject_id: string|null}> $sessions */
        /** @var list<array{id: string, session_id: string, enrolment_id: string, status: string, left_at_period: int|null, recorded_at_device: CarbonImmutable}> $events */
        $result = app(ApplySyncBatch::class)->handle(new SyncBatch('0196a000-0000-7000-8000-000000000001', CarbonImmutable::parse('2026-05-06T04:00:00Z'), $sessions, $events));

        /** @var array<string, mixed> */
        return $result->resource;
    } finally {
        app()->forgetInstance(AccessContext::class);
        app(CurrentSchool::class)->clear();
    }
}

it('refuses the day\'s roll-call taker who does not hold attendance.roll_call.take (S156)', function (): void {
    $f = S::school();
    [$session, $event] = [S::id(), S::id()];

    // Karma is section A's class facilitator, so its taker today, but this access holds only the sync.
    $answer = pushAs($f['school'], $f['karma'], $f['karmaStaff']->id, ['attendance.sync'], [S::morning($session, $f['a'])], [S::mark($event, $session, $f['tashi'], 'absent')]);

    expect($answer['sessions'])->toBe([['client_id' => $session, 'id' => null]])
        ->and($answer['events'])->toBe([['id' => $event, 'outcome' => 'rejected', 'code' => 'not_your_section', 'mark' => null]])
        ->and(inSchool($f['school'], fn () => AttendanceSession::query()->count()))->toBe(0);
});

it('refuses the whole push of a caller with no staff record (S156)', function (): void {
    $f = S::school();
    $session = S::id();

    expect(fn () => pushAs($f['school'], $f['deki'], null, ['attendance.sync', 'attendance.roll_call.take', 'attendance.roll_call.any'], [S::morning($session, $f['a'])], [S::mark(S::id(), $session, $f['tashi'], 'absent')]))
        ->toThrow(AuthorizationException::class);
    expect(inSchool($f['school'], fn () => AttendanceSession::query()->count()))->toBe(0);
});

it('answers 409 resource.id_conflict for an event or session id another school holds, and keeps nothing (S159)', function (): void {
    $other = S::school();
    [$theirSession, $theirEvent] = [S::id(), S::id()];
    S::push($other['school'], $other['karma'], S::body([S::morning($theirSession, $other['a'])], [S::mark($theirEvent, $theirSession, $other['tashi'], 'absent')]))->assertOk();

    $f = S::school();
    $mine = S::id();
    S::push($f['school'], $f['karma'], S::body([S::morning($mine, $f['a'])], [S::mark($theirEvent, $mine, $f['tashi'], 'absent')]))
        ->assertStatus(409)
        ->assertJsonPath('code', 'resource.id_conflict');
    S::push($f['school'], $f['karma'], S::body([S::morning($theirSession, $f['a'])], []))
        ->assertStatus(409)
        ->assertJsonPath('code', 'resource.id_conflict');

    expect(S::state($f['school'])['marks'])->toBe([])
        ->and(inSchool($f['school'], fn () => [AttendanceSession::query()->count(), AttendanceMarkEvent::query()->count()]))->toBe([0, 0]);
});

it('labels every rejection code', function (): void {
    foreach (RejectionCode::cases() as $code) {
        $key = 'attendance.rejection_code.'.$code->value;
        expect(__($key))->not->toBe($key, "{$key} has no label");
    }
});

/**
 * The forms of writing a mark (S52): its state set or the model saved or deleted (a variable named for a mark), a
 * static or query-builder write on the model, a write through a session's marks(), and a table or raw SQL write.
 *
 * @return array<string, string> name => pattern
 */
function markWriterPatterns(): array
{
    return [
        'state set' => '/\$\w*mark\w*->(status|left_at_period|winning_event_id|change_seq|session_id|enrolment_id)\s*=(?![=>])/i',
        'pointer set' => '/->(winning_event_id|change_seq)\s*=(?![=>])/',
        'model written' => '/\$\w*mark\w*->(save|saveQuietly|delete|deleteQuietly|forceDelete|update|updateQuietly|push|fill|forceFill|setAttribute|increment|decrement)\(/i',
        'static or query write' => '/AttendanceMark::(create|forceCreate|insert|insertOrIgnore|upsert|updateOrCreate|firstOrCreate|updateOrInsert|destroy|query\(\)[^;]*?->(update|insert|insertOrIgnore|upsert|delete|forceDelete|increment|decrement|updateOrInsert)\()/s',
        'relation write' => '/->marks\(\)[^;]*?->(create|createMany|save|saveMany|update|delete|insert|upsert)\(/s',
        'table write' => '/DB::table\(\s*[\'"]attendance_marks[\'"]/',
        'raw SQL write' => '/(update|insert\s+into|delete\s+from)\s+attendance_marks\b/i',
    ];
}

it('catches every form of writing a mark in its source guard', function (string $source): void {
    expect(array_any(markWriterPatterns(), fn (string $pattern): bool => preg_match($pattern, $source) === 1))->toBeTrue();
})->with([
    'status set' => ['$mark->status = MarkStatus::Absent;'],
    'left at set' => ['$theMark->left_at_period = 3;'],
    'pointer set' => ['$row->winning_event_id = $id;'],
    'change number set' => ['$row->change_seq = 9;'],
    'saved' => ['$mark->save();'],
    'deleted' => ['$mark->delete();'],
    'updated' => ['$mark->update([\'status\' => \'absent\']);'],
    'created' => ['AttendanceMark::create([\'status\' => \'absent\']);'],
    'query update' => ["AttendanceMark::query()\n    ->where('session_id', \$id)\n    ->update(['status' => 'absent']);"],
    'query delete' => ['AttendanceMark::query()->whereKey($id)->delete();'],
    'query insert' => ['AttendanceMark::query()->insert($rows);'],
    'relation write' => ['$session->marks()->create([]);'],
    'table write' => ["DB::table('attendance_marks')->where('id', \$id)->update([]);"],
    'raw update' => ["DB::statement('update attendance_marks set status = ?', ['absent']);"],
    'raw insert' => ["\$db->insert('insert into attendance_marks (id) values (?)', [\$id]);"],
]);

it('leaves the reads of marks alone in its source guard', function (string $source): void {
    expect(array_any(markWriterPatterns(), fn (string $pattern): bool => preg_match($pattern, $source) === 1))->toBeFalse();
})->with([
    'status compared' => ['if ($mark->status === MarkStatus::Absent) {'],
    'status in an array' => ["['status' => \$mark->status->value]"],
    'query read' => ["AttendanceMark::query()->where('session_id', \$id)->get();"],
    'raw read' => ["->selectRaw('attendance_marks.enrolment_id, attendance_marks.status')"],
]);

it('writes marks only through ApplyMark', function (): void {
    $writers = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())) as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php' || str_contains($file->getPathname(), '/Factories/')) {
            continue;
        }
        $source = (string) file_get_contents($file->getPathname());
        if (array_any(markWriterPatterns(), fn (string $pattern): bool => preg_match($pattern, $source) === 1)) {
            $writers[] = str_replace(app_path().'/', '', $file->getPathname());
        }
    }

    expect($writers)->toBe(['Modules/Attendance/Sync/ApplyMark.php']);
});
