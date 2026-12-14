<?php

declare(strict_types=1);

use App\Modules\Attendance\EventOutcome;
use App\Modules\Attendance\Events\AttendanceBatchApplied;
use App\Modules\Attendance\Jobs\SendAbsenceAlert;
use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AbsenceAlert;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\Models\ChildLeaveRequest;
use App\Modules\Attendance\Queries\ChildLeaveDays;
use App\Modules\Attendance\Sync\ApplyAcceptedLeave;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Role;
use App\Platform\Identity\SubjectKind;
use App\Platform\Notifications\Mail\NoticeMail;
use App\Platform\Notifications\Models\InboxNotification;
use App\Platform\Sync\SyncCounter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ActsInSchool;
use Tests\Support\AttendanceSync as S;
use Tests\Support\ChildLeaves as L;

/*
 * Leave for a child (S34): a parent asks for school days from today up to 90 days ahead; the section's roll-call
 * taker on the first day answers; an accepted leave becomes the `leave` default mark of a morning roll call made
 * later, and the pull's prefill. The clock is Wednesday 6 May 2026 in Thimphu (S::NOW).
 */

beforeEach(function (): void {
    Mail::fake();
});

it('asks leave for a child for school days only, trimming a weekend and a holiday at either end', function (): void {
    $f = S::school();
    [$mother, $parent] = L::parentOf($f['school'], $f['choki']);
    // Mon 11 and Fri 15 May are holidays at the ends, Wed 13 one inside; Sat 9 and Sun 17 are a weekend.
    L::holiday($f['school'], '2026-05-11');
    L::holiday($f['school'], '2026-05-13');
    L::holiday($f['school'], '2026-05-15');

    $response = L::ask($f['school'], $parent, $f['choki'], L::body('2026-05-09', '2026-05-17'))->assertCreated();

    $response->assertJsonPath('data.first_day', '2026-05-12')
        ->assertJsonPath('data.last_day', '2026-05-14')
        ->assertJsonPath('data.school_days', 2)
        ->assertJsonPath('data.status', 'waiting')
        ->assertJsonPath('data.reason', 'sick')
        ->assertJsonPath('data.note', 'Fever since last night')
        ->assertJsonPath('data.student_id', $f['choki']->student_id)
        ->assertJsonPath('data.section_id', $f['a']->id)
        ->assertJsonPath('data.section_label', 'V · A')
        ->assertJsonPath('data.asked_by', 'Sonam Lhamo');

    $stored = L::stored($f['school'], L::id($response));
    expect($stored->asked_by_guardian_id)->toBe($mother->id)
        ->and($stored->first_day->toDateString())->toBe('2026-05-12')
        ->and($stored->answered_by_staff_id)->toBeNull();

    // A single school day, today, is fine; so is a span with no trimming.
    L::ask($f['school'], $parent, $f['tashi'], L::body(S::TODAY, S::TODAY))->assertNotFound();
    [, $tashiParent] = L::parentOf($f['school'], $f['tashi'], 'Ugyen Dorji', 'ugyen@example.com');
    L::ask($f['school'], $tashiParent, $f['tashi'], L::body(S::TODAY, S::TODAY))->assertCreated()->assertJsonPath('data.school_days', 1);
});

it('refuses a start in the past, a day over 90 days ahead and a span of only closures', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    L::holiday($f['school'], '2026-05-11');

    L::ask($f['school'], $parent, $f['choki'], L::body('2026-05-05', '2026-05-07'))
        ->assertStatus(422)->assertJsonPath('code', 'child_leave.start_in_past');
    // 6 May + 90 days is Tue 4 August: the last day allowed.
    L::ask($f['school'], $parent, $f['choki'], L::body('2026-08-03', '2026-08-05'))
        ->assertStatus(422)->assertJsonPath('code', 'child_leave.too_far_ahead');
    // Sat 9 to Mon 11: a weekend and a holiday.
    L::ask($f['school'], $parent, $f['choki'], L::body('2026-05-09', '2026-05-11'))
        ->assertStatus(422)->assertJsonPath('code', 'child_leave.no_school_day');
    // The last day before the first.
    L::ask($f['school'], $parent, $f['choki'], L::body('2026-05-08', '2026-05-07'))
        ->assertStatus(422)->assertJsonPath('code', 'validation.failed')->assertJsonValidationErrors('last_day');
    // A note over 500 characters, and an unknown reason.
    L::ask($f['school'], $parent, $f['choki'], L::body('2026-05-07', '2026-05-07', note: str_repeat('a', 501)))
        ->assertStatus(422)->assertJsonValidationErrors('note');
    L::ask($f['school'], $parent, $f['choki'], L::body('2026-05-07', '2026-05-07', reason: 'holiday'))
        ->assertStatus(422)->assertJsonValidationErrors('reason');

    L::ask($f['school'], $parent, $f['choki'], L::body('2026-08-03', '2026-08-04'))->assertCreated();
    expect(inSchool($f['school'], fn (): int => ChildLeaveRequest::query()->count()))->toBe(1);
});

it('needs a note for Other', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);

    L::ask($f['school'], $parent, $f['choki'], L::body('2026-05-07', '2026-05-07', 'other', null))
        ->assertStatus(422)->assertJsonPath('code', 'child_leave.note_required');
    L::ask($f['school'], $parent, $f['choki'], L::body('2026-05-07', '2026-05-07', 'other', '   '))
        ->assertStatus(422)->assertJsonPath('code', 'child_leave.note_required');
    L::ask($f['school'], $parent, $f['choki'], L::body('2026-05-07', '2026-05-07', 'family', null))
        ->assertCreated()->assertJsonPath('data.note', null);
    L::ask($f['school'], $parent, $f['choki'], L::body('2026-05-08', '2026-05-08', 'other', '  A wedding  '))
        ->assertCreated()->assertJsonPath('data.note', 'A wedding');
});

it('refuses an overlap with a waiting or accepted request, and allows one over a declined request', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    $waiting = L::asked($f['school'], $parent, $f['choki'], L::body('2026-05-11', '2026-05-12'));
    $accepted = L::asked($f['school'], $parent, $f['choki'], L::body('2026-05-18', '2026-05-19'));
    L::answer($f['school'], $f['karma'], $accepted, true)->assertOk();

    L::ask($f['school'], $parent, $f['choki'], L::body('2026-05-12', '2026-05-14'))
        ->assertStatus(409)->assertJsonPath('code', 'child_leave.overlaps')
        ->assertJsonPath('overlapping', ['id' => $waiting, 'first_day' => '2026-05-11', 'last_day' => '2026-05-12']);
    L::ask($f['school'], $parent, $f['choki'], L::body('2026-05-15', '2026-05-18'))
        ->assertStatus(409)->assertJsonPath('overlapping.id', $accepted);
    // Weekend days trimmed first: Sat 16 to Sun 17 next to an accepted Mon 18 is no school day, not an overlap.
    L::ask($f['school'], $parent, $f['choki'], L::body('2026-05-13', '2026-05-17'))->assertCreated()
        ->assertJsonPath('data.last_day', '2026-05-15');

    L::answer($f['school'], $f['karma'], $waiting, false, 'Exams that week')->assertOk();
    L::ask($f['school'], $parent, $f['choki'], L::body('2026-05-11', '2026-05-12'))->assertCreated();

    // Another child's leave on the same days is no overlap.
    [, $tashiParent] = L::parentOf($f['school'], $f['tashi'], 'Ugyen Dorji', 'ugyen@example.com');
    L::ask($f['school'], $tashiParent, $f['tashi'], L::body('2026-05-18', '2026-05-19'))->assertCreated();
});

it('tells the class facilitator, or the principal when the section has none', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);

    $id = L::asked($f['school'], $parent, $f['choki'], L::body('2026-05-07', '2026-05-08', note: 'Fever since last night'));

    expect(L::inbox($f['school'], 'attendance.child_leave_asked'))->toBe([
        ['staff', $f['karmaStaff']->id, 'Leave asked for Choki Wangmo', 'Sonam Lhamo asks leave for Choki Wangmo (V · A), Thu 7 May to Fri 8 May. Sick: Fever since last night.'],
    ]);
    $row = inSchool($f['school'], fn () => InboxNotification::query()->where('type', 'attendance.child_leave_asked')->sole());
    expect($row->target_kind)->toBe('attendance.child_leave')
        ->and($row->target_id)->toBe($id)
        ->and($row->student_id)->toBe($f['choki']->student_id);
    // The asked notice is not emailed.
    Mail::assertNothingSent();

    // A section with no class facilitator: the principal takes its roll call and hears of the leave.
    $c = inSchool($f['school'], fn (): Section => Section::factory()->create(['academic_year_id' => $f['year']->id, 'class_id' => $f['five']->id, 'name' => 'C', 'class_facilitator_staff_id' => null]));
    $dawa = inSchool($f['school'], fn () => S::placed($c, 'Dawa', 1, '2026-03-01'));
    [, $dawaParent] = L::parentOf($f['school'], $dawa, 'Kinley Om', 'kinley@example.com');
    L::ask($f['school'], $dawaParent, $dawa, L::body('2026-05-07', '2026-05-07', 'family', null))->assertCreated();

    expect(L::inbox($f['school'], 'attendance.child_leave_asked')[1])->toBe(
        ['staff', $f['dekiStaff']->id, 'Leave asked for Dawa Wangmo', 'Kinley Om asks leave for Dawa Wangmo (V · C), Thu 7 May. Family.'],
    );
});

it('lets the taker accept or decline with a note, tells the family, and refuses anyone else', function (): void {
    $f = S::school();
    [$mother, $parent] = L::parentOf($f['school'], $f['choki']);
    inSchool($f['school'], fn () => bindLogin(SubjectKind::Student, $f['choki']->student_id));
    L::named($f['school'], $f['karmaStaff'], 'Karma Dorji');
    L::named($f['school'], $f['dekiStaff'], 'Deki Choden');
    $first = L::asked($f['school'], $parent, $f['choki'], L::body('2026-05-07', '2026-05-08'));
    $second = L::asked($f['school'], $parent, $f['choki'], L::body('2026-05-11', '2026-05-11'));

    // Pema facilitates B, not A; an accountant holds no child_leave.decide.
    L::answer($f['school'], $f['pema'], $first, true)->assertForbidden()->assertJsonPath('code', 'child_leave.not_yours_to_answer');
    $accountant = ActsInSchool::userWithRole($f['school'], Role::Accountant);
    L::answer($f['school'], $accountant, $first, true)->assertForbidden();

    L::answer($f['school'], $f['karma'], $first, true, 'Get well soon')->assertOk()
        ->assertJsonPath('data.status', 'accepted')
        ->assertJsonPath('data.answer_note', 'Get well soon')
        ->assertJsonPath('data.answered_by', 'Karma Dorji');
    $stored = L::stored($f['school'], $first);
    expect($stored->answered_by_staff_id)->toBe($f['karmaStaff']->id)
        ->and($stored->answered_at)->not->toBeNull();

    // Answered once: a second answer is refused.
    L::answer($f['school'], $f['karma'], $first, false)->assertStatus(409)->assertJsonPath('code', 'child_leave.not_waiting');

    // The principal answers any section's (attendance.roll_call.any).
    L::answer($f['school'], $f['deki'], $second, false)->assertOk()->assertJsonPath('data.status', 'declined')->assertJsonPath('data.answer_note', null);

    $studentId = $f['choki']->student_id;
    expect(L::inbox($f['school'], 'attendance.child_leave_answered'))->toBe([
        ['guardian', $mother->id, 'Leave accepted: Choki', 'Karma Dorji accepted leave for Choki Wangmo, Thu 7 May to Fri 8 May.'],
        ['student', $studentId, 'Leave accepted', 'Your leave for Thu 7 May to Fri 8 May was accepted by Karma Dorji.'],
        ['guardian', $mother->id, 'Leave declined: Choki', 'Deki Choden declined leave for Choki Wangmo, Mon 11 May. Call the school office if you need to talk about it.'],
        ['student', $studentId, 'Leave declined', 'Your leave for Mon 11 May was declined by Deki Choden.'],
    ]);
    Mail::assertSent(NoticeMail::class, fn (NoticeMail $mail): bool => $mail->hasTo('sonam@example.com') && $mail->hasSubject('Leave request answered'));
});

it('lets the parent cancel only while waiting', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    [, $father] = L::parentOf($f['school'], $f['choki'], 'Ugyen Dorji', 'ugyen@example.com');
    $waiting = L::asked($f['school'], $parent, $f['choki'], L::body('2026-05-07', '2026-05-07'));
    $accepted = L::asked($f['school'], $parent, $f['choki'], L::body('2026-05-11', '2026-05-11'));
    L::answer($f['school'], $f['karma'], $accepted, true)->assertOk();

    // The other current guardian may cancel what the first asked.
    L::cancel($f['school'], $father, $f['choki'], $waiting)->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect(L::stored($f['school'], $waiting)->answered_by_staff_id)->toBeNull();

    L::cancel($f['school'], $parent, $f['choki'], $waiting)->assertStatus(409)->assertJsonPath('code', 'child_leave.not_waiting');
    L::cancel($f['school'], $parent, $f['choki'], $accepted)->assertStatus(409)->assertJsonPath('code', 'child_leave.not_waiting');
    // A cancelled request is no longer waiting for the taker either.
    L::answer($f['school'], $f['karma'], $waiting, true)->assertStatus(409)->assertJsonPath('code', 'child_leave.not_waiting');
    // Its days are free again.
    L::ask($f['school'], $parent, $f['choki'], L::body('2026-05-07', '2026-05-07'))->assertCreated();
});

it('marks an accepted child on leave in a morning session created later, and pre-fills the pull', function (): void {
    $f = S::school();
    Queue::fake([SendAbsenceAlert::class]);
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    [, $zekoParent] = L::parentOf($f['school'], $f['zeko'], 'Ugyen Dorji', 'ugyen@example.com');
    $choki = L::asked($f['school'], $parent, $f['choki'], L::body(S::TODAY, '2026-05-07'));
    L::answer($f['school'], $f['karma'], $choki, true)->assertOk();
    // Zeko's is still waiting: no leave yet.
    L::asked($f['school'], $zekoParent, $f['zeko'], L::body(S::TODAY, S::TODAY));

    $pull = S::pull($f['school'], $f['karma'])->assertOk();
    expect($pull->json('sections.0.roster.*.enrolment_id'))->toBe([$f['choki']->id, $f['tashi']->id, $f['zeko']->id])
        ->and($pull->json('sections.0.roster.*.prefill'))->toBe(['leave', null, null]);

    $session = S::id();
    S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], []))->assertOk();

    // The leave stands as the server's event at the time of accepting (M2), so a phone's mark is weighed against it.
    $leave = S::eventOf($f['school'], (string) S::markIn($f['school'], $session, $f['choki'])->winning_event_id);
    expect(S::markIn($f['school'], $session, $f['choki'])->status->value)->toBe('leave')
        ->and($leave?->device_id)->toBe(ApplyAcceptedLeave::SERVER_DEVICE)
        ->and($leave?->recorded_by_staff_id)->toBe($f['karmaStaff']->id)
        ->and($leave?->effective_recorded_at->toIso8601ZuluString())->toBe('2026-05-06T04:00:00Z')
        ->and($leave?->replaced_event_id)->toBeNull()
        ->and(S::markIn($f['school'], $session, $f['tashi'])->status->value)->toBe('present')
        ->and(S::markIn($f['school'], $session, $f['zeko'])->status->value)->toBe('present');
    $stored = inSchool($f['school'], fn (): AttendanceSession => AttendanceSession::query()->findOrFail($session));
    expect($stored->roster_count)->toBe(3)->and($stored->present_count)->toBe(2);

    // The facilitator may still change it; a leave default sends no absence alert.
    Queue::assertNothingPushed();

    // Tomorrow is covered too; the day after is not.
    expect(inSchool($f['school'], fn (): array => app(ChildLeaveDays::class)->acceptedOn($f['a']->id, CarbonImmutable::parse('2026-05-07'))))
        ->toBe([$f['choki']->student_id])
        ->and(inSchool($f['school'], fn (): array => app(ChildLeaveDays::class)->acceptedOn($f['a']->id, CarbonImmutable::parse('2026-05-08'))))
        ->toBe([])
        // A student placed in another section that day is not on this section's list.
        ->and(inSchool($f['school'], fn (): array => app(ChildLeaveDays::class)->acceptedOn($f['b']->id, CarbonImmutable::parse('2026-05-07'))))
        ->toBe([]);
});

it('weighs a phone\'s mark against the leave\'s acceptance time in a new roll call, as in a saved one (M2)', function (): void {
    $f = S::school();
    Queue::fake([SendAbsenceAlert::class]);
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    [, $zekoParent] = L::parentOf($f['school'], $f['zeko'], 'Ugyen Dorji', 'ugyen@example.com');
    $choki = L::asked($f['school'], $parent, $f['choki'], L::body(S::TODAY, S::TODAY));
    $zeko = L::asked($f['school'], $zekoParent, $f['zeko'], L::body(S::TODAY, S::TODAY));
    // Both accepted at 10:00.
    L::answer($f['school'], $f['karma'], $choki, true)->assertOk();
    L::answer($f['school'], $f['karma'], $zeko, true)->assertOk();

    // The phone's roster was pulled at 09:50: Choki tapped absent at 09:58, before the acceptance; Zeko at 10:01, after.
    Carbon::setTestNow('2026-05-06 04:02:00');
    [$session, $before, $after] = [S::id(), S::id(), S::id()];
    $response = S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], [
        S::mark($before, $session, $f['choki'], 'absent', '2026-05-06T03:58:00Z'),
        S::mark($after, $session, $f['zeko'], 'absent', '2026-05-06T04:01:00Z'),
    ], '2026-05-06T04:02:00Z'))->assertOk();

    expect(S::byEvent(S::json($response), 'outcome'))->toBe([$before => 'superseded', $after => 'applied'])
        ->and(S::markIn($f['school'], $session, $f['choki'])->status)->toBe(MarkStatus::Leave)
        ->and(S::markIn($f['school'], $session, $f['zeko'])->status)->toBe(MarkStatus::Absent);
    // No absence alert for the child on accepted leave.
    Queue::assertPushed(SendAbsenceAlert::class, fn (SendAbsenceAlert $job): bool => $job->enrolmentId === $f['zeko']->id);
    Queue::assertNotPushed(SendAbsenceAlert::class, fn (SendAbsenceAlert $job): bool => $job->enrolmentId === $f['choki']->id);
});

it('leaves a roll call saved before the acceptance as it was', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    $id = L::asked($f['school'], $parent, $f['choki'], L::body(S::TODAY, S::TODAY));

    $session = S::id();
    S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], []))->assertOk();
    $before = S::markIn($f['school'], $session, $f['choki']);

    L::answer($f['school'], $f['karma'], $id, true)->assertOk();

    $after = S::markIn($f['school'], $session, $f['choki']);
    expect($after->status->value)->toBe('present')
        ->and($after->change_seq)->toBe($before->change_seq);
    // The pull still pre-fills the leave for the app's next roll call screen.
    $pull = S::pull($f['school'], $f['karma'])->assertOk();
    expect($pull->json('sections.0.roster.0.prefill'))->toBe('leave');
});

it('turns the absent marks of roll calls saved before the acceptance to leave, through a server event (S240)', function (): void {
    $f = S::school();
    Queue::fake([SendAbsenceAlert::class]);
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    [, $tashiParent] = L::parentOf($f['school'], $f['tashi'], 'Ugyen Dorji', 'ugyen@example.com');
    $choki = L::asked($f['school'], $parent, $f['choki'], L::body(S::TODAY, '2026-05-08'));
    $tashi = L::asked($f['school'], $tashiParent, $f['tashi'], L::body(S::TODAY, S::TODAY));

    // Wednesday's roll call: Choki and Tashi absent. Thursday's: Choki absent.
    [$wednesday, $thursday] = [S::id(), S::id()];
    [$chokiAbsent, $tashiAbsent] = [S::id(), S::id()];
    S::push($f['school'], $f['karma'], S::body([S::morning($wednesday, $f['a'])], [
        S::mark($chokiAbsent, $wednesday, $f['choki'], 'absent'),
        S::mark($tashiAbsent, $wednesday, $f['tashi'], 'absent'),
    ]))->assertOk();
    Carbon::setTestNow('2026-05-07 04:00:00');
    S::push($f['school'], $f['karma'], S::body([S::morning($thursday, $f['a'], '2026-05-07')], [S::mark(S::id(), $thursday, $f['choki'], 'absent', '2026-05-07T03:55:00Z')], '2026-05-07T04:00:00Z'))->assertOk();

    // Friday: the leave is accepted. Tashi's is declined.
    Carbon::setTestNow('2026-05-08 04:00:00');
    Event::fake([AttendanceBatchApplied::class]);
    L::answer($f['school'], $f['karma'], $choki, true)->assertOk();
    L::answer($f['school'], $f['karma'], $tashi, false)->assertOk();

    foreach ([$wednesday, $thursday] as $session) {
        $mark = S::markIn($f['school'], $session, $f['choki']);
        $event = S::eventOf($f['school'], (string) $mark->winning_event_id);
        expect($mark->status)->toBe(MarkStatus::Leave)
            ->and($event?->status)->toBe(MarkStatus::Leave)
            ->and($event?->outcome)->toBe(EventOutcome::Applied)
            ->and($event?->recorded_by_staff_id)->toBe($f['karmaStaff']->id)
            ->and($event?->device_id)->toBe(ApplyAcceptedLeave::SERVER_DEVICE)
            ->and($event?->effective_recorded_at->toIso8601ZuluString())->toBe('2026-05-08T04:00:00Z');
    }
    expect(S::eventOf($f['school'], (string) S::markIn($f['school'], $wednesday, $f['choki'])->winning_event_id)?->replaced_event_id)->toBe($chokiAbsent)
        ->and(S::markIn($f['school'], $wednesday, $f['tashi'])->status)->toBe(MarkStatus::Absent)
        ->and(S::markIn($f['school'], $wednesday, $f['zeko'])->status)->toBe(MarkStatus::Present)
        ->and(inSchool($f['school'], fn (): int => AttendanceSession::query()->findOrFail($wednesday)->present_count))->toBe(1);
    // The family asked for the leave: no alert or note on top of the answer.
    Event::assertNotDispatched(AttendanceBatchApplied::class);

    // A phone's older absence arriving now loses to the leave; a later mark still wins.
    $older = S::id();
    $later = S::id();
    Carbon::setTestNow('2026-05-08 04:02:00');
    $answer = S::push($f['school'], $f['deki'], S::body([], [
        S::mark($older, $wednesday, $f['choki'], 'absent', '2026-05-08T03:59:00Z'),
        S::mark($later, $thursday, $f['choki'], 'present', '2026-05-08T04:01:00Z'),
    ], '2026-05-08T04:02:00Z'));
    expect(S::byEvent(S::json($answer), 'outcome'))->toBe([$older => 'superseded', $later => 'applied']);
});

it('closes an open absence alert when the leave turns today\'s absence to leave, so a later absence alerts again (M1)', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    $id = L::asked($f['school'], $parent, $f['choki'], L::body(S::TODAY, S::TODAY));

    // Choki absent at 09:50; the family is alerted.
    $session = S::id();
    S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], [S::mark(S::id(), $session, $f['choki'], 'absent', '2026-05-06T03:50:00Z')]))->assertOk();
    $alerts = fn (): array => inSchool($f['school'], fn (): array => AbsenceAlert::query()->orderBy('sent_at')->orderBy('id')->get()
        ->map(fn (AbsenceAlert $alert): bool => $alert->corrected_at !== null)->all());
    expect($alerts())->toBe([false]);

    // 10:00: the leave is accepted, the mark turns to leave and the alert is closed with no extra note.
    L::answer($f['school'], $f['karma'], $id, true)->assertOk();
    expect(S::markIn($f['school'], $session, $f['choki'])->status)->toBe(MarkStatus::Leave)
        ->and($alerts())->toBe([true])
        ->and(inSchool($f['school'], fn (): int => InboxNotification::query()->where('type', 'attendance.present_after_all')->count()))->toBe(0);

    // 10:02: the facilitator marks Choki absent after all. The family hears of this new absence.
    Carbon::setTestNow('2026-05-06 04:02:00');
    S::push($f['school'], $f['karma'], S::body([], [S::mark(S::id(), $session, $f['choki'], 'absent', '2026-05-06T04:01:00Z')], '2026-05-06T04:02:00Z'))->assertOk();
    expect($alerts())->toBe([true, false]);
});

it('leaves a roll call alone in a finalised month, and takes the attendance counter lock first', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    $id = L::asked($f['school'], $parent, $f['choki'], L::body(S::TODAY, S::TODAY));
    $session = S::id();
    S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], [S::mark(S::id(), $session, $f['choki'], 'absent')]))->assertOk();
    S::finalised(['2026-05']);

    $locks = lockingSelects(fn () => L::answer($f['school'], $f['karma'], $id, true)->assertOk());

    // After the request's own idempotency key: the counter, then the leave request (as a push: the counter first).
    $own = array_values(array_filter($locks, fn (string $sql): bool => ! str_contains($sql, 'idempotency_keys')));
    expect($own[0] ?? null)->toBe(SyncCounter::LOCK)
        ->and($own[1] ?? '')->toContain('child_leave_requests')
        ->and(S::markIn($f['school'], $session, $f['choki'])->status)->toBe(MarkStatus::Absent);
});
