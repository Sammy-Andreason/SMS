<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\CancelLeave;
use App\Modules\Leave\Actions\CheckIn;
use App\Modules\Leave\Approvals\LeaveRequestsQueue;
use App\Modules\Leave\Contracts\LeaveApprovals;
use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\LedgerKind;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\People\Actions\ArchiveStaff;
use App\Modules\People\Actions\RestoreStaff;
use App\Modules\People\Models\Staff;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalQueues;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Notifications\Mail\NoticeMail;
use App\Platform\Notifications\Models\DeviceToken;
use App\Platform\Notifications\Models\InboxNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Support\ActsInSchool;
use Tests\Support\ChildLeaves;
use Tests\Support\LeaveAsks;
use Tests\Support\LeaveLedgers;

/*
 * Deciding leave (plan L5, T27 to T31, Review Focus 1). The clock is Wednesday 10 March 2027, 10:00 in Thimphu: leave
 * year 2027 (the January start), granted. Karma Dorji (a facilitator) asks; Pema Choden (principal) and Deki Wangmo
 * (school admin) decide. Casual leave gives 10 days, earned leave 12.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-03-10 04:00:00');
    Mail::fake();
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** Another member of staff of $f's school with $role, named $name, their leave year opened, signed in. */
function decideStaff(LeaveAsks $f, Role $role, string $email, string $name): User
{
    ActsInSchool::none();
    $user = ActsInSchool::userWithRole($f->school, $role, $email);
    ChildLeaves::named($f->school, ActsInSchool::staffOf($f->school, $email), $name);
    // Joined after Grant now: Grant now again opens their year too (it opens only what is not opened, T120).
    ActsInSchool::signedIn($f->school, $f->admin);
    LeaveLedgers::grantNow();
    ActsInSchool::signedIn($f->school, $user);

    return $user;
}

/**
 * $staff's day on $date, as [status, source, marked by], or null with no row.
 *
 * @return array{StaffDayStatus, StaffDaySource, ?string}|null
 */
function staffDay(Staff $staff, string $date): ?array
{
    $day = StaffAttendanceDay::query()->where('staff_id', $staff->id)->where('date', $date)->first();

    return $day === null ? null : [$day->status, $day->source, $day->marked_by_user_id];
}

it('approves: writes one taken line, the balance drops by the days, and the staff member is told in the inbox, by push and by email', function (): void {
    $f = LeaveAsks::school();
    DeviceToken::factory()->create(['user_id' => $f->karma->id]);
    $request = $f->ask($f->karma);

    $f->approve($f->principal, $request, '  Enjoy the wedding  ');

    expect($request->status)->toBe(LeaveRequestStatus::Approved)
        ->and($request->decision)->toBe(ApprovalDecision::Approved)
        ->and($request->decided_by_user_id)->toBe($f->principal->id)
        ->and($request->decided_at?->toIso8601ZuluString())->toBe('2027-03-10T04:00:00Z')
        ->and($request->decision_reason)->toBe('Enjoy the wedding');

    // The only line on a request (Grant now wrote the grant lines).
    $line = LeaveLedgerLine::query()->whereNotNull('leave_request_id')->sole();
    expect([$line->kind, $line->days, $line->leave_year, $line->staff_id, $line->leave_type_id, $line->leave_request_id, $line->recorded_by_user_id])
        ->toBe([LedgerKind::Taken, -3.0, 2027, $f->karmaStaff->id, $request->leave_type_id, $request->id, $f->principal->id]);

    $balance = LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Casual, 2027);
    expect([$balance->balance, $balance->taken, $balance->waiting, $balance->available])->toBe([7.0, 3.0, 0.0, 7.0]);

    $by = $f->principal->display_name;
    expect(ChildLeaves::inbox($f->school, 'leave.request_decided'))->toBe([
        ['staff', $f->karmaStaff->id, 'Leave approved', "Casual leave for Mon 15 Mar to Wed 17 Mar (3 days) was approved by {$by}. Note: Enjoy the wedding"],
    ]);
    $row = InboxNotification::query()->where('type', 'leave.request_decided')->sole();
    expect([$row->target_kind, $row->target_id])->toBe(['leave.request', $request->id]);

    $pushes = fakePush()->sent();
    expect($pushes)->toHaveCount(1)
        ->and($pushes[0]['message']->recordId)->toBe($request->id);
    Mail::assertSent(NoticeMail::class, fn (NoticeMail $mail): bool => $mail->hasTo('karma@example.com') && $mail->hasSubject('Your leave request was decided'));

    // The days are not today's: no day is marked.
    expect(StaffAttendanceDay::query()->count())->toBe(0);
});

it('rejects with a required reason and leaves the balance unchanged', function (): void {
    $f = LeaveAsks::school();
    $request = $f->ask($f->karma);

    foreach (['', '   ', str_repeat('a', 501)] as $reason) {
        expect(fn () => $f->reject($f->admin, $request, $reason))
            ->toThrow(fn (FieldError $e) => expect([$e->field, $e->message()])->toBe(['note', 'Please give a short reason.']));
    }
    expect($request->refresh()->status)->toBe(LeaveRequestStatus::Waiting);

    $f->reject($f->admin, $request, ' We are short of staff that week ');

    expect($request->status)->toBe(LeaveRequestStatus::Rejected)
        ->and($request->decision)->toBe(ApprovalDecision::Rejected)
        ->and($request->decided_by_user_id)->toBe($f->admin->id)
        ->and($request->decision_reason)->toBe('We are short of staff that week')
        ->and(LeaveLedgerLine::query()->where('leave_request_id', $request->id)->exists())->toBeFalse();
    $balance = LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Casual, 2027);
    expect([$balance->balance, $balance->taken, $balance->waiting, $balance->available])->toBe([10.0, 0.0, 0.0, 10.0]);

    $by = $f->admin->display_name;
    expect(ChildLeaves::inbox($f->school, 'leave.request_decided'))->toBe([
        ['staff', $f->karmaStaff->id, 'Leave not approved', "Casual leave for Mon 15 Mar to Wed 17 Mar (3 days) was not approved by {$by}. Your casual leave balance is unchanged. Note: We are short of staff that week"],
    ]);
    Mail::assertSent(NoticeMail::class, fn (NoticeMail $mail): bool => $mail->hasTo('karma@example.com') && $mail->hasSubject('Your leave request was decided'));

    // An approval's note is at most 500 characters too, and may be left out.
    $next = $f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22']);
    expect(fn () => $f->approve($f->principal, $next, str_repeat('a', 501)))
        ->toThrow(fn (FieldError $e) => expect([$e->field, $e->message()])->toBe(['note', 'Keep the note to 500 characters or fewer.']));
    expect($f->approve($f->principal, $next, '   ')->decision_reason)->toBeNull();
    expect(ChildLeaves::inbox($f->school, 'leave.request_decided')[1][3])->toBe("Casual leave for Mon 22 Mar (1 day) was approved by {$f->principal->display_name}.");
});

it('refuses the requester deciding their own leave, even as principal, and lets the school admin decide it', function (): void {
    $f = LeaveAsks::school();
    $own = $f->ask($f->principal, ['from_date' => '2027-03-22', 'to_date' => '2027-03-23']);
    $denied = [403, 'leave.request.not_yours_to_decide', 'You cannot decide this leave. Your own leave is decided by someone else.'];

    expect(LeaveAsks::refusal(fn () => $f->approve($f->principal, $own)))->toBe($denied)
        ->and(LeaveAsks::refusal(fn () => $f->reject($f->principal, $own)))->toBe($denied)
        ->and($own->refresh()->status)->toBe(LeaveRequestStatus::Waiting)
        ->and(LeaveLedgerLine::query()->where('leave_request_id', $own->id)->exists())->toBeFalse();

    // Their own request, whoever submitted it: the staff member's leave is never theirs to decide (T27).
    // A request for Pema submitted by someone else (its maker is set once, so it is a request of its own).
    ActsInSchool::signedIn($f->school, $f->admin);
    $forPema = LeaveLedgers::waiting($f->principalStaff, LeaveSystemKey::Earned, '2027-04-05', '2027-04-05', 1, 2027);
    expect($forPema->submitted_by_user_id)->not->toBe($f->principal->id)
        ->and(LeaveAsks::refusal(fn () => $f->approve($f->principal, $forPema)))->toBe($denied)
        ->and(LeaveAsks::refusal(fn () => $f->reject($f->principal, $forPema)))->toBe($denied)
        ->and($forPema->refresh()->status)->toBe(LeaveRequestStatus::Waiting);

    // The school admin decides it.
    expect($f->approve($f->admin, $own)->status)->toBe(LeaveRequestStatus::Approved)
        ->and(LeaveLedgers::balance($f->principalStaff, LeaveSystemKey::Casual, 2027)->taken)->toBe(2.0);
});

it('refuses a facilitator and a second decision', function (): void {
    $f = LeaveAsks::school();
    $request = $f->ask($f->karma);
    $sonam = decideStaff($f, Role::Facilitator, 'sonam@example.com', 'Sonam Dema');
    // Lacking the permission is not "your own leave" (L5 review m2): the short sentence only.
    $denied = [403, 'leave.request.not_yours_to_decide', 'You cannot decide this leave.'];

    // A facilitator holds no leave.request.decide: not another's, not their own.
    expect(LeaveAsks::refusal(fn () => $f->approve($sonam, $request)))->toBe($denied)
        ->and(LeaveAsks::refusal(fn () => $f->reject($sonam, $request)))->toBe($denied)
        ->and(LeaveAsks::refusal(fn () => $f->approve($f->karma, $request)))->toBe($denied);

    $f->approve($f->principal, $request);

    $decided = [409, 'leave.request.not_waiting', 'This leave was already decided or cancelled.'];
    expect(LeaveAsks::refusal(fn () => $f->approve($f->admin, $request)))->toBe($decided)
        ->and(LeaveAsks::refusal(fn () => $f->reject($f->admin, $request)))->toBe($decided)
        ->and(LeaveLedgerLine::query()->where('leave_request_id', $request->id)->count())->toBe(1)
        ->and($request->refresh()->decided_by_user_id)->toBe($f->principal->id);

    // A cancelled request is decided by nobody.
    $cancelled = $f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22']);
    app(CancelLeave::class)->handle($cancelled);
    expect(LeaveAsks::refusal(fn () => $f->approve($f->principal, $cancelled)))->toBe($decided)
        ->and(LeaveAsks::refusal(fn () => $f->reject($f->principal, $cancelled)))->toBe($decided)
        ->and(ChildLeaves::inbox($f->school, 'leave.request_decided'))->toHaveCount(1);
});

it('refuses approval when the balance no longer covers it', function (): void {
    $f = LeaveAsks::school();
    $request = $f->ask($f->karma);
    // An older request of 9 days, made before the asking rules held it to the balance, approved first: 1 day is left.
    ActsInSchool::signedIn($f->school, $f->admin);
    LeaveLedgers::approve(LeaveLedgers::waiting($f->karmaStaff, LeaveSystemKey::Casual, '2027-04-05', '2027-04-15', 9, 2027));

    expect(LeaveAsks::refusal(fn () => $f->approve($f->principal, $request)))
        ->toBe([409, 'leave.request.over_balance', 'This is 3 days, but Karma Dorji has 1 day of casual leave left.'])
        ->and($request->refresh()->status)->toBe(LeaveRequestStatus::Waiting)
        ->and(LeaveLedgerLine::query()->where('leave_request_id', $request->id)->exists())->toBeFalse();

    // Rejecting it is still possible.
    expect($f->reject($f->principal, $request)->status)->toBe(LeaveRequestStatus::Rejected);
});

it('sets today\'s mark to leave when the approved leave covers today, unless already checked in', function (): void {
    $f = LeaveAsks::school();

    // Karma's leave covers today (Wednesday 10 March) and tomorrow: today is marked, tomorrow is not yet.
    $today = $f->ask($f->karma, ['from_date' => '2027-03-10', 'to_date' => '2027-03-11']);
    $f->approve($f->principal, $today);
    expect(staffDay($f->karmaStaff, '2027-03-10'))->toBe([StaffDayStatus::Leave, StaffDaySource::LeaveApproval, $f->principal->id])
        ->and(staffDay($f->karmaStaff, '2027-03-11'))->toBeNull()
        ->and(StaffAttendanceDay::query()->where('staff_id', $f->karmaStaff->id)->sole()->checked_in_at)->toBeNull();

    // Sonam checked in this morning, then asked for today: present stays.
    $sonam = decideStaff($f, Role::Facilitator, 'sonam@example.com', 'Sonam Dema');
    $sonamStaff = ActsInSchool::staffOf($f->school, 'sonam@example.com');
    ActsInSchool::signedIn($f->school, $sonam);
    app(CheckIn::class)->handle();
    $f->approve($f->principal, $f->ask($sonam, ['from_date' => '2027-03-10', 'to_date' => '2027-03-10']));
    expect(staffDay($sonamStaff, '2027-03-10'))->toBe([StaffDayStatus::Present, StaffDaySource::CheckIn, null]);

    // Leave that does not cover today marks nothing.
    $f->approve($f->principal, $f->ask($sonam, ['from_date' => '2027-03-15', 'to_date' => '2027-03-16']));
    expect(StaffAttendanceDay::query()->where('staff_id', $sonamStaff->id)->count())->toBe(1);

    // Today a holiday (declared after the asking): no school day, so nothing is marked.
    $tashi = decideStaff($f, Role::Librarian, 'tashi@example.com', 'Tashi Yangzom');
    $tashiStaff = ActsInSchool::staffOf($f->school, 'tashi@example.com');
    $holiday = $f->ask($tashi, ['from_date' => '2027-03-10', 'to_date' => '2027-03-12']);
    ActsInSchool::none();
    ChildLeaves::holiday($f->school, '2027-03-10');
    $f->approve($f->principal, $holiday);
    expect(StaffAttendanceDay::query()->where('staff_id', $tashiStaff->id)->exists())->toBeFalse();
});

it('marks the school\'s today, not the UTC date, late in the UTC evening (review minor 5)', function (): void {
    // 19:00 UTC on Tuesday 9 March is 01:00 on Wednesday 10 March in Thimphu.
    Carbon::setTestNow('2027-03-09 19:00:00');
    $f = LeaveAsks::school();
    $f->approve($f->principal, $f->ask($f->karma, ['from_date' => '2027-03-10', 'to_date' => '2027-03-10']));

    expect(staffDay($f->karmaStaff, '2027-03-10'))->toBe([StaffDayStatus::Leave, StaffDaySource::LeaveApproval, $f->principal->id])
        ->and(staffDay($f->karmaStaff, '2027-03-09'))->toBeNull();
});

it('overwrites an office leave mark today with the approval\'s (T159, L5 review m5)', function (): void {
    $f = LeaveAsks::school();
    $request = $f->ask($f->karma, ['from_date' => '2027-03-10', 'to_date' => '2027-03-10']);
    $office = StaffAttendanceDay::factory()->create([
        'staff_id' => $f->karmaStaff->id, 'date' => '2027-03-10', 'status' => StaffDayStatus::Leave, 'source' => StaffDaySource::Office, 'marked_by_user_id' => $f->admin->id,
    ]);

    $f->approve($f->principal, $request);

    $day = StaffAttendanceDay::query()->where('staff_id', $f->karmaStaff->id)->sole();
    expect($day->id)->toBe($office->id)
        ->and([$day->status, $day->source, $day->marked_by_user_id, $day->checked_in_at])->toBe([StaffDayStatus::Leave, StaffDaySource::LeaveApproval, $f->principal->id, null]);
});

it('overwrites an office absent mark today with leave', function (): void {
    $f = LeaveAsks::school();
    $request = $f->ask($f->karma, ['from_date' => '2027-03-10', 'to_date' => '2027-03-10']);
    $absent = StaffAttendanceDay::factory()->create([
        'staff_id' => $f->karmaStaff->id, 'date' => '2027-03-10', 'status' => StaffDayStatus::Absent, 'source' => StaffDaySource::Office, 'marked_by_user_id' => $f->admin->id,
    ]);

    $f->approve($f->principal, $request);

    expect(StaffAttendanceDay::query()->where('staff_id', $f->karmaStaff->id)->sole()->id)->toBe($absent->id)
        ->and(staffDay($f->karmaStaff, '2027-03-10'))->toBe([StaffDayStatus::Leave, StaffDaySource::LeaveApproval, $f->principal->id]);
});

it('takes a closed year\'s held-back days on approval and lapses them on rejection, ending the year at 0', function (): void {
    // Asked on 1 December 2027 for days in December; still waiting when leave year 2028 opens.
    Carbon::setTestNow('2027-12-01 04:00:00');
    $f = LeaveAsks::school();
    $earned = $f->ask($f->karma, ['type' => LeaveSystemKey::Earned, 'from_date' => '2027-12-13', 'to_date' => '2027-12-15']);
    $casual = $f->ask($f->karma, ['type' => LeaveSystemKey::Casual, 'from_date' => '2027-12-09', 'to_date' => '2027-12-10']);

    Carbon::setTestNow('2028-01-03 04:00:00');
    LeaveLedgers::runDaily();
    // Earned: 12 less the 3 waiting, 9 carried into 2028; casual: 10 less the 2 waiting, 8 lapsed. The 5 wait in 2027.
    expect(LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Earned, 2027)->balance)->toBe(3.0)
        ->and(LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Casual, 2027)->balance)->toBe(2.0);

    // Decided on 3 January: the approval takes the days in 2027, the rejection lapses them there.
    $f->approve($f->principal, $earned);
    $f->reject($f->admin, $casual);
    // The rejection says the days lapsed, not that the balance is unchanged (review m2).
    expect(ChildLeaves::inbox($f->school, 'leave.request_decided')[1][3])
        ->toBe("Casual leave for Thu 9 Dec to Fri 10 Dec (2 days) was not approved by {$f->admin->display_name}. Its leave year has closed, so these days have lapsed. Note: We are short of staff that week");

    foreach ([LeaveSystemKey::Earned, LeaveSystemKey::Casual] as $key) {
        $closed = LeaveLedgers::balance($f->karmaStaff, $key, 2027);
        expect([$closed->balance, $closed->waiting, $closed->available])->toBe([0.0, 0.0, 0.0])
            ->and(LeaveLedgers::ledgerSum($f->karmaStaff, $key, 2027))->toBe(0.0);
    }
    $lines = LeaveLedgerLine::query()->whereNotNull('leave_request_id')->orderBy('days')->get();
    expect($lines->map(fn (LeaveLedgerLine $l): array => [$l->leave_request_id, $l->kind, $l->days, $l->leave_year])->all())->toBe([
        [$earned->id, LedgerKind::Taken, -3.0, 2027],
        [$casual->id, LedgerKind::Lapse, -2.0, 2027],
    ]);
    // The new year's carry-forward never counted them.
    expect(LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Earned, 2028)->balance)->toBe(21.0)
        ->and(LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Casual, 2028)->balance)->toBe(10.0);
});

it('holds a closed year\'s request to that year\'s held-back days, however much the new year has (L5 review m6)', function (): void {
    Carbon::setTestNow('2027-12-01 04:00:00');
    $f = LeaveAsks::school();
    $earned = $f->ask($f->karma, ['type' => LeaveSystemKey::Earned, 'from_date' => '2027-12-13', 'to_date' => '2027-12-15']);
    Carbon::setTestNow('2028-01-03 04:00:00');
    LeaveLedgers::runDaily();
    // 2027 holds back exactly its 3 waiting days; then one of them goes by hand, as no Action allows (2 left there).
    ActsInSchool::signedIn($f->school, $f->admin);
    LeaveLedgers::takeOverBalance(LeaveLedgers::waiting($f->karmaStaff, LeaveSystemKey::Earned, '2027-12-20', '2027-12-20', 1, 2027));
    expect(LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Earned, 2027)->balance)->toBe(2.0)
        ->and(LeaveLedgers::balance($f->karmaStaff, LeaveSystemKey::Earned, 2028)->balance)->toBe(21.0);

    expect(LeaveAsks::refusal(fn () => $f->approve($f->principal, $earned)))
        ->toBe([409, 'leave.request.over_balance', 'This is 3 days, but Karma Dorji has 2 days of earned leave left.'])
        ->and(LeaveLedgerLine::query()->where('leave_request_id', $earned->id)->exists())->toBeFalse();
});

it('lists who else is on leave or waiting over any of the days, not only the first', function (): void {
    $f = LeaveAsks::school();
    // Karma asks Monday 15 to Friday 19 March.
    $request = $f->ask($f->karma, ['from_date' => '2027-03-15', 'to_date' => '2027-03-19']);
    // Deki is approved for Thursday 18; Sonam waits from Friday 19; Pema waits from Monday 22 (after); Tashi was
    // turned down for Tuesday 16.
    $f->approve($f->principal, $f->ask($f->admin, ['from_date' => '2027-03-18', 'to_date' => '2027-03-18']));
    $sonam = decideStaff($f, Role::Facilitator, 'sonam@example.com', 'Sonam Dema');
    $f->ask($sonam, ['from_date' => '2027-03-19', 'to_date' => '2027-03-22']);
    $f->ask($f->principal, ['from_date' => '2027-03-22', 'to_date' => '2027-03-23']);
    $tashi = decideStaff($f, Role::Librarian, 'tashi@example.com', 'Tashi Yangzom');
    $f->reject($f->principal, $f->ask($tashi, ['from_date' => '2027-03-16', 'to_date' => '2027-03-16']));

    ActsInSchool::signedIn($f->school, $f->principal);
    expect(app(LeaveApprovals::class)->find($request->id)?->alsoOnLeave)->toBe(['Deki Wangmo', 'Sonam Dema']);
});

it('counts waiting requests for the approvals inbox, never the viewer\'s own', function (): void {
    $f = LeaveAsks::school();
    $karmas = $f->ask($f->karma);
    $f->ask($f->principal, ['from_date' => '2027-03-22', 'to_date' => '2027-03-23']);

    $count = function (User $user) use ($f): int {
        ActsInSchool::signedIn($f->school, $user);

        return app(LeaveRequestsQueue::class)->count();
    };
    expect($count($f->principal))->toBe(1)
        ->and($count($f->admin))->toBe(2)
        ->and($count($f->karma))->toBe(0);

    // The inbox lists the queue for the deciders only.
    ActsInSchool::signedIn($f->school, $f->principal);
    app(ApprovalQueues::class)->forget();
    expect(array_map(fn ($q) => $q->key(), app(ApprovalQueues::class)->for(app(AccessContext::class))))->toContain('leave.requests');
    ActsInSchool::signedIn($f->school, $f->karma);
    app(ApprovalQueues::class)->forget();
    expect(app(ApprovalQueues::class)->for(app(AccessContext::class)))->toBe([]);

    // Decided, it no longer waits.
    $f->approve($f->admin, $karmas);
    expect($count($f->principal))->toBe(0)
        ->and($count($f->admin))->toBe(1)
        ->and(LeaveRequest::query()->where('status', LeaveRequestStatus::Waiting)->count())->toBe(1);

    // Someone archived no longer waits for a decision: their request leaves the count and the lists (review minor 11),
    // and is back once they are restored.
    $sonam = decideStaff($f, Role::Facilitator, 'sonam@example.com', 'Sonam Dema');
    $sonams = $f->ask($sonam, ['from_date' => '2027-03-24', 'to_date' => '2027-03-24']);
    $sonamStaff = ActsInSchool::staffOf($f->school, 'sonam@example.com');
    expect($count($f->admin))->toBe(2);
    ActsInSchool::signedIn($f->school, $f->admin);
    app(ArchiveStaff::class)->handle($sonamStaff);
    expect($count($f->admin))->toBe(1)
        ->and(array_map(fn ($view) => $view->id, app(LeaveApprovals::class)->waiting()))->not->toContain($sonams->id);
    ActsInSchool::signedIn($f->school, $f->admin);
    app(RestoreStaff::class)->handle($sonamStaff->refresh());
    expect($count($f->admin))->toBe(2);
});
