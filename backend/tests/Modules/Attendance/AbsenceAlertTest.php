<?php

declare(strict_types=1);

use App\Modules\Attendance\Jobs\SendAbsenceAlert;
use App\Modules\Attendance\Jobs\SendPresentAfterAll;
use App\Modules\Attendance\Models\AbsenceAlert;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\Support\DayNotices;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\School\Models\Section;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\SubjectKind;
use App\Platform\Notifications\Mail\NoticeMail;
use App\Platform\Notifications\Models\DeviceToken;
use App\Platform\Notifications\Models\InboxNotification;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AttendanceSync as S;

/*
 * Absence alerts (S29): one per child and day, to the family, only for today's roll call within the alert window;
 * and the "marked present after all" note, once, only after an alert. The clock is Wednesday 6 May 2026, 10:00 in
 * Thimphu (S::NOW); the alert window is 4 hours by default.
 */

beforeEach(function (): void {
    Mail::fake();
});

/**
 * Links a guardian named $name (with $email) to $enrolment's student, with a login and one device; returns the
 * guardian.
 */
function alertGuardian(School $school, Enrolment $enrolment, string $name, ?string $email, bool $primary = true): Guardian
{
    return inSchool($school, function () use ($enrolment, $name, $email, $primary): Guardian {
        $guardian = Guardian::factory()->create(['name' => $name, 'email' => $email]);
        GuardianStudent::factory()->create(['guardian_id' => $guardian->id, 'student_id' => $enrolment->student_id, 'is_primary' => $primary]);
        $user = bindLogin(SubjectKind::Guardian, $guardian->id);
        DeviceToken::factory()->create(['user_id' => $user->id]);

        return $guardian;
    });
}

/**
 * The inbox rows of $school, as [recipient kind, recipient id, title, student id], in order of recipient.
 *
 * @return list<array{0: string, 1: string, 2: string, 3: string|null}>
 */
function inboxRows(School $school, ?string $type = null): array
{
    return inSchool($school, fn (): array => array_values(InboxNotification::query()
        ->when($type !== null, fn ($q) => $q->where('type', $type))
        ->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (InboxNotification $n): array => [$n->recipient_kind->value, $n->recipient_id, $n->title, $n->student_id])
        ->all()));
}

/**
 * A morning roll call of section A on $date (today) by Karma, with $marks [enrolment, status, recorded at]; returns
 * the session id.
 *
 * @param  array{school: School, a: Section, karma: User}  $f  S::school()
 * @param  list<array{0: Enrolment, 1: string, 2?: string}>  $marks
 */
function rollCall(array $f, array $marks, ?string $sessionId = null, string $date = S::TODAY): string
{
    $sessionId ??= S::id();
    $events = array_map(fn (array $m): array => S::mark(S::id(), $sessionId, $m[0], $m[1], $m[2] ?? '2026-05-06T03:55:00Z'), $marks);
    S::push($f['school'], $f['karma'], S::body([S::morning($sessionId, $f['a'], $date)], $events))->assertOk();

    return $sessionId;
}

/** Runs $job by hand in $school, as the worker would once its delay is up (anything else queued is ignored). */
function runAlertJob(School $school, mixed $job): void
{
    if ($job instanceof SendAbsenceAlert || $job instanceof SendPresentAfterAll) {
        inSchool($school, fn () => $job->handle(app(DayNotices::class)));
    }
}

it('alerts every linked guardian and the student with a login once, in the inbox, by push and by email', function (): void {
    $f = S::school();
    $mother = alertGuardian($f['school'], $f['choki'], 'Sonam Lhamo', 'sonam@example.com');
    $father = alertGuardian($f['school'], $f['choki'], 'Ugyen Dorji', null, primary: false);
    inSchool($f['school'], fn () => DeviceToken::factory()->create(['user_id' => bindLogin(SubjectKind::Student, $f['choki']->student_id)->id]));

    $session = rollCall($f, [[$f['choki'], 'absent']]);

    $studentId = $f['choki']->student_id;
    expect(inboxRows($f['school']))->toBe([
        ['guardian', $mother->id, 'Choki is absent today', $studentId],
        ['guardian', $father->id, 'Choki is absent today', $studentId],
        ['student', $studentId, 'You are marked absent today', $studentId],
    ]);

    $bodies = inSchool($f['school'], fn (): array => InboxNotification::query()->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (InboxNotification $n): array => [$n->body, $n->target_kind, $n->target_id])->all());
    expect($bodies)->toBe([
        ['Choki Wangmo was marked absent at roll call in V · A, Wed 6 May. If this is wrong, call the school office.', 'attendance.day', $session],
        ['Choki Wangmo was marked absent at roll call in V · A, Wed 6 May. If this is wrong, call the school office.', 'attendance.day', $session],
        ['You were marked absent at roll call in V · A, Wed 6 May. If this is wrong, tell your class facilitator.', 'attendance.day', $session],
    ]);

    // One push to each of the three devices, and one email: only the mother has an address.
    expect(fakePush()->sent())->toHaveCount(3);
    Mail::assertSent(NoticeMail::class, 1);
    Mail::assertSent(NoticeMail::class, fn (NoticeMail $mail): bool => $mail->hasTo('sonam@example.com') && $mail->hasSubject('Absence at roll call'));

    $alert = inSchool($f['school'], fn (): AbsenceAlert => AbsenceAlert::query()->sole());
    expect($alert->enrolment_id)->toBe($f['choki']->id)
        ->and($alert->attendance_date->toDateString())->toBe(S::TODAY)
        ->and($alert->corrected_at)->toBeNull();
});

it('queues the alert five minutes on, on the notifications queue', function (): void {
    $f = S::school();
    Queue::fake([SendAbsenceAlert::class, SendPresentAfterAll::class]);

    rollCall($f, [[$f['choki'], 'absent']]);

    Queue::assertPushedOn('notifications', SendAbsenceAlert::class);
    Queue::assertPushed(SendAbsenceAlert::class, fn (SendAbsenceAlert $job): bool => $job->enrolmentId === $f['choki']->id
        && $job->date === S::TODAY && $job->delay === 300 && $job->schoolId === $f['school']->id);
    Queue::assertPushed(SendAbsenceAlert::class, 1);
    Queue::assertNotPushed(SendPresentAfterAll::class);
});

it('sends one alert for an absence pushed twice and saved again', function (): void {
    $f = S::school();
    $mother = alertGuardian($f['school'], $f['choki'], 'Sonam Lhamo', 'sonam@example.com');

    $session = S::id();
    $event = S::mark(S::id(), $session, $f['choki'], 'absent');
    $body = S::body([S::morning($session, $f['a'])], [$event]);
    S::push($f['school'], $f['karma'], $body)->assertOk();
    // The same batch again (a phone that did not hear the answer): a replay applies nothing.
    S::push($f['school'], $f['karma'], $body)->assertOk();
    // Saved again: a new event, later, absent again. It applies, but the day's alert is already sent.
    S::push($f['school'], $f['karma'], S::body([], [S::mark(S::id(), $session, $f['choki'], 'absent', '2026-05-06T03:58:00Z')]))->assertOk();

    expect(inboxRows($f['school']))->toHaveCount(1)
        ->and(inboxRows($f['school'])[0][1])->toBe($mother->id)
        ->and(inSchool($f['school'], fn (): int => AbsenceAlert::query()->count()))->toBe(1)
        ->and(fakePush()->sent())->toHaveCount(1);
    Mail::assertSent(NoticeMail::class, 1);

    // The job run again by hand (a retry) sends nothing either.
    runAlertJob($f['school'], inSchool($f['school'], fn () => new SendAbsenceAlert($f['choki']->id, S::TODAY)));
    expect(inboxRows($f['school']))->toHaveCount(1);
});

it('sends nothing when the absence was corrected before the job ran', function (): void {
    $f = S::school();
    alertGuardian($f['school'], $f['choki'], 'Sonam Lhamo', 'sonam@example.com');
    Queue::fake([SendAbsenceAlert::class, SendPresentAfterAll::class]);

    $session = rollCall($f, [[$f['choki'], 'absent', '2026-05-06T03:50:00Z']]);
    // Two minutes on, the facilitator sees the mistake and marks Choki present.
    S::push($f['school'], $f['karma'], S::body([], [S::mark(S::id(), $session, $f['choki'], 'present', '2026-05-06T03:52:00Z')]))->assertOk();

    // The correction queues its note at once; there was no alert, so it says nothing.
    Queue::assertPushed(SendPresentAfterAll::class, 1);
    foreach (Queue::pushed(SendPresentAfterAll::class) as $job) {
        runAlertJob($f['school'], $job);
    }
    // Five minutes on the alert runs and finds Choki present.
    Queue::assertPushed(SendAbsenceAlert::class, 1);
    foreach (Queue::pushed(SendAbsenceAlert::class) as $job) {
        runAlertJob($f['school'], $job);
    }

    expect(inboxRows($f['school']))->toBe([])
        ->and(inSchool($f['school'], fn (): int => AbsenceAlert::query()->count()))->toBe(0)
        ->and(fakePush()->sent())->toBe([]);
    Mail::assertNothingSent();
});

it('sends nothing for yesterday\'s roll call synced this morning', function (): void {
    $f = S::school();
    alertGuardian($f['school'], $f['choki'], 'Sonam Lhamo', 'sonam@example.com');
    Queue::fake([SendAbsenceAlert::class, SendPresentAfterAll::class]);

    // Taken offline yesterday (Tuesday 5 May) at 09:00 and synced now. The first roll call applies (S160), on
    // yesterday's session, but no alert goes out: only today's roll call alerts.
    rollCall($f, [[$f['choki'], 'absent', '2026-05-05T03:00:00Z']], date: '2026-05-05');
    // Even recorded within the window (a phone whose clock ran a day late is clamped to now): still yesterday.
    rollCall($f, [[$f['tashi'], 'absent', '2026-05-06T03:59:00Z']], date: '2026-05-05');

    $yesterday = inSchool($f['school'], fn (): AttendanceSession => AttendanceSession::query()->sole());
    expect($yesterday->attendance_date->toDateString())->toBe('2026-05-05')
        ->and(S::markIn($f['school'], $yesterday->id, $f['choki'])->status->value)->toBe('absent')
        ->and(S::markIn($f['school'], $yesterday->id, $f['tashi'])->status->value)->toBe('absent');
    Queue::assertNotPushed(SendAbsenceAlert::class);
    Queue::assertNotPushed(SendPresentAfterAll::class);
    expect(inboxRows($f['school']))->toBe([]);
});

it('sends nothing for an absence recorded more than the window ago', function (): void {
    $f = S::school();
    Queue::fake([SendAbsenceAlert::class, SendPresentAfterAll::class]);

    // The window is 4 hours: 06:00 in Thimphu is exactly 4 hours back and alerts; a second earlier does not.
    rollCall($f, [
        [$f['choki'], 'absent', '2026-05-06T00:00:00Z'],
        [$f['tashi'], 'absent', '2026-05-05T23:59:59Z'],
    ]);

    Queue::assertPushed(SendAbsenceAlert::class, 1);
    Queue::assertPushed(SendAbsenceAlert::class, fn (SendAbsenceAlert $job): bool => $job->enrolmentId === $f['choki']->id);
});

it('follows the school\'s alert window setting', function (): void {
    $f = S::school();
    S::setting($f['school'], $f['deki'], 'attendance.alert_within_hours', 1);
    Queue::fake([SendAbsenceAlert::class, SendPresentAfterAll::class]);

    rollCall($f, [
        [$f['choki'], 'absent', '2026-05-06T03:00:00Z'],
        [$f['tashi'], 'absent', '2026-05-06T02:59:59Z'],
    ]);

    Queue::assertPushed(SendAbsenceAlert::class, 1);
    Queue::assertPushed(SendAbsenceAlert::class, fn (SendAbsenceAlert $job): bool => $job->enrolmentId === $f['choki']->id);
});

it('sends the present-after-all note once, only after an alert was sent', function (): void {
    $f = S::school();
    $mother = alertGuardian($f['school'], $f['choki'], 'Sonam Lhamo', 'sonam@example.com');
    $tashiMother = alertGuardian($f['school'], $f['tashi'], 'Dechen Wangmo', 'dechen@example.com');
    inSchool($f['school'], fn () => bindLogin(SubjectKind::Student, $f['choki']->student_id));

    // Choki absent (alerted); Tashi marked present by an event, never absent: no note for Tashi.
    $session = rollCall($f, [[$f['choki'], 'absent', '2026-05-06T03:50:00Z'], [$f['tashi'], 'present', '2026-05-06T03:50:00Z']]);
    expect(inboxRows($f['school'], 'attendance.present_after_all'))->toBe([]);

    // Choki arrives: marked present. The family hears once.
    S::push($f['school'], $f['karma'], S::body([], [S::mark(S::id(), $session, $f['choki'], 'present', '2026-05-06T03:52:00Z')]))->assertOk();
    $studentId = $f['choki']->student_id;
    expect(inboxRows($f['school'], 'attendance.present_after_all'))->toBe([
        ['guardian', $mother->id, 'Choki was marked present after all', $studentId],
        ['student', $studentId, 'You are marked present after all', $studentId],
    ]);
    Mail::assertSent(NoticeMail::class, fn (NoticeMail $mail): bool => $mail->hasTo('sonam@example.com') && $mail->hasSubject('Attendance corrected'));
    expect(inSchool($f['school'], fn (): AbsenceAlert => AbsenceAlert::query()->sole())->corrected_at)->not->toBeNull();

    // The note's job run again by hand (a retry) sends nothing more.
    runAlertJob($f['school'], inSchool($f['school'], fn () => new SendPresentAfterAll($f['choki']->id, S::TODAY)));

    expect(inboxRows($f['school'], 'attendance.absent'))->toHaveCount(2)
        ->and(inboxRows($f['school'], 'attendance.present_after_all'))->toHaveCount(2)
        ->and(array_column(inboxRows($f['school']), 1))->not->toContain($tashiMother->id);
});

it('sends the present-after-all note for a correction that syncs after the alert window (I1)', function (): void {
    $f = S::school();
    $mother = alertGuardian($f['school'], $f['choki'], 'Sonam Lhamo', 'sonam@example.com');

    // 09:50 in Thimphu: Choki absent, the family alerted.
    $session = rollCall($f, [[$f['choki'], 'absent', '2026-05-06T03:50:00Z']]);

    // Corrected to present at 09:52 on a phone gone offline, which syncs at 15:00: five hours on, past the 4 hour window.
    Carbon::setTestNow('2026-05-06 09:00:00');
    $late = S::id();
    $response = S::push($f['school'], $f['karma'], S::body([], [S::mark($late, $session, $f['choki'], 'present', '2026-05-06T03:52:00Z')], '2026-05-06T09:00:00Z'))->assertOk();

    expect(S::answer($response, $late)['outcome'])->toBe('applied')
        ->and(array_column(inboxRows($f['school']), 2))->toBe(['Choki is absent today', 'Choki was marked present after all'])
        ->and(array_unique(array_column(inboxRows($f['school']), 1)))->toBe([$mother->id])
        ->and(inSchool($f['school'], fn (): AbsenceAlert => AbsenceAlert::query()->sole())->corrected_at)->not->toBeNull();

    // The family was told "present after all" today, so a later absence that syncs just as late must reach them too (S272):
    // their last message may never say present while the mark says absent.
    $again = S::id();
    S::push($f['school'], $f['karma'], S::body([], [S::mark($again, $session, $f['choki'], 'absent', '2026-05-06T03:54:00Z')], '2026-05-06T09:00:00Z'))->assertOk();
    expect(S::markOf($f['school'], $session, $f['choki'])?->status->value)->toBe('absent')
        ->and(array_column(inboxRows($f['school']), 2))->toBe(['Choki is absent today', 'Choki was marked present after all', 'Choki is absent today'])
        ->and(inSchool($f['school'], fn (): int => AbsenceAlert::query()->whereNull('corrected_at')->count()))->toBe(1);
});

it('still alerts nobody for a late absence when only another child, or no one, was corrected today (S272)', function (): void {
    $f = S::school();
    alertGuardian($f['school'], $f['choki'], 'Sonam Lhamo', 'sonam@example.com');
    alertGuardian($f['school'], $f['tashi'], 'Dechen Wangmo', 'dechen@example.com');

    // Choki was alerted and corrected; Tashi was never alerted.
    $session = rollCall($f, [[$f['choki'], 'absent', '2026-05-06T03:50:00Z']]);
    Carbon::setTestNow('2026-05-06 09:00:00');
    S::push($f['school'], $f['karma'], S::body([], [S::mark(S::id(), $session, $f['choki'], 'present', '2026-05-06T03:52:00Z')], '2026-05-06T09:00:00Z'))->assertOk();
    $before = count(inboxRows($f['school']));

    S::push($f['school'], $f['karma'], S::body([], [S::mark(S::id(), $session, $f['tashi'], 'absent', '2026-05-06T03:54:00Z')], '2026-05-06T09:00:00Z'))->assertOk();

    expect(count(inboxRows($f['school'])))->toBe($before);
});

it('alerts again when a corrected absence is marked again, once per absent spell (S188)', function (): void {
    $f = S::school();
    $mother = alertGuardian($f['school'], $f['choki'], 'Sonam Lhamo', 'sonam@example.com');
    $mark = fn (string $session, string $status, string $at) => S::push($f['school'], $f['karma'], S::body([], [S::mark(S::id(), $session, $f['choki'], $status, $at)]))->assertOk();

    // Absent (alerted), present (note), absent again: the family's last message must match the mark.
    $session = rollCall($f, [[$f['choki'], 'absent', '2026-05-06T03:40:00Z']]);
    $mark($session, 'present', '2026-05-06T03:42:00Z');
    $mark($session, 'absent', '2026-05-06T03:44:00Z');
    // Absent once more by another event in the same spell: nothing new.
    $mark($session, 'absent', '2026-05-06T03:46:00Z');
    runAlertJob($f['school'], inSchool($f['school'], fn () => new SendAbsenceAlert($f['choki']->id, S::TODAY)));

    expect(array_column(inboxRows($f['school']), 2))->toBe([
        'Choki is absent today',
        'Choki was marked present after all',
        'Choki is absent today',
    ])->and(array_unique(array_column(inboxRows($f['school']), 1)))->toBe([$mother->id]);

    // Present again: one note for the second spell, and the day's two alerts are both corrected.
    $mark($session, 'present', '2026-05-06T03:48:00Z');
    expect(array_column(inboxRows($f['school']), 2))->toHaveCount(4)
        ->and(inboxRows($f['school'])[3][2])->toBe('Choki was marked present after all')
        ->and(inSchool($f['school'], fn (): int => AbsenceAlert::query()->whereNull('corrected_at')->count()))->toBe(0)
        ->and(inSchool($f['school'], fn (): int => AbsenceAlert::query()->count()))->toBe(2);
});

it('says the absence was changed to leave, not present (S188)', function (): void {
    $f = S::school();
    alertGuardian($f['school'], $f['choki'], 'Sonam Lhamo', 'sonam@example.com');
    inSchool($f['school'], fn () => bindLogin(SubjectKind::Student, $f['choki']->student_id));

    $session = rollCall($f, [[$f['choki'], 'absent', '2026-05-06T03:50:00Z']]);
    S::push($f['school'], $f['karma'], S::body([], [S::mark(S::id(), $session, $f['choki'], 'leave', '2026-05-06T03:52:00Z')]))->assertOk();

    $notes = inSchool($f['school'], fn (): array => InboxNotification::query()->where('type', 'attendance.present_after_all')->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (InboxNotification $n): array => [$n->title, $n->body])->all());
    expect($notes)->toBe([
        ["Choki's absence was changed to leave", "Choki Wangmo's absence at roll call in V · A, Wed 6 May was changed to leave."],
        ['Your absence was changed to leave', 'Your absence at roll call in V · A, Wed 6 May was changed to leave.'],
    ]);
    Mail::assertSent(NoticeMail::class, fn (NoticeMail $mail): bool => $mail->hasTo('sonam@example.com') && $mail->hasSubject('Attendance corrected')
        && ! str_contains($mail->text, 'present'));
    foreach (fakePush()->sent() as $push) {
        expect($push['message']->notification())->toBe(['title' => 'New notice', 'body' => 'Open the app to read it.']);
    }
});

it('names only the right child for a parent with two children', function (): void {
    $f = S::school();
    $parent = alertGuardian($f['school'], $f['choki'], 'Sonam Lhamo', 'sonam@example.com');
    inSchool($f['school'], fn () => GuardianStudent::factory()->create(['guardian_id' => $parent->id, 'student_id' => $f['tashi']->student_id, 'is_primary' => true]));

    rollCall($f, [[$f['choki'], 'absent']]);

    $rows = inSchool($f['school'], fn (): array => InboxNotification::query()->get()->all());
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->recipient_id)->toBe($parent->id)
        ->and($rows[0]->student_id)->toBe($f['choki']->student_id)
        ->and($rows[0]->title)->toBe('Choki is absent today')
        ->and($rows[0]->body)->toContain('Choki Wangmo')
        ->and($rows[0]->title.$rows[0]->body)->not->toContain('Tashi');
    Mail::assertSent(NoticeMail::class, fn (NoticeMail $mail): bool => str_contains($mail->text, 'Choki') && ! str_contains($mail->text, 'Tashi'));
});

it('puts no name in the push', function (): void {
    $f = S::school();
    alertGuardian($f['school'], $f['choki'], 'Sonam Lhamo', 'sonam@example.com');

    $session = rollCall($f, [[$f['choki'], 'absent', '2026-05-06T03:50:00Z']]);
    S::push($f['school'], $f['karma'], S::body([], [S::mark(S::id(), $session, $f['choki'], 'present', '2026-05-06T03:52:00Z')]))->assertOk();

    $sent = fakePush()->sent();
    expect($sent)->toHaveCount(2);
    foreach ($sent as $push) {
        $message = $push['message'];
        expect(array_keys($message->data()))->toBe(['type', 'school_id', 'record_id'])
            ->and($message->data()['record_id'])->toBe($session)
            ->and($message->notification())->toBe(['title' => 'New notice', 'body' => 'Open the app to read it.']);
        $all = json_encode([$message->data(), $message->notification()], JSON_THROW_ON_ERROR);
        expect($all)->not->toContain('Choki')
            ->and($all)->not->toContain('Wangmo')
            ->and($all)->not->toContain('present"')
            ->and($all)->not->toContain('V · A');
    }
    expect(array_map(fn (array $push): string => $push['message']->data()['type'], $sent))->toBe(['attendance.absent', 'attendance.present_after_all']);
});
