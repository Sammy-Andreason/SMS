<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\AdjustLeaveBalance;
use App\Modules\Leave\Actions\CancelLeave;
use App\Modules\Leave\Contracts\LeaveApprovals;
use App\Modules\Leave\Contracts\LeaveRequestView;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\LedgerKind;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\People\Models\StaffPosition;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Http\Problem;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\ChildLeaves;
use Tests\Support\LeaveAsks;
use Tests\Support\LeaveLedgers;

/*
 * Part 3's leave approvals contract (plan L5, N12; part 3's "Needs from Part 2" item 2): the waiting and decided
 * requests, one request's view, and the decision, through the same Actions the web page uses. The clock is Wednesday
 * 10 March 2027, 10:00 in Thimphu. Karma Dorji asks; Pema Choden (principal) and Deki Wangmo (school admin) decide.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-03-10 04:00:00');
    Mail::fake();
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** The contract, as $user in $f's school. */
function approvalsAs(LeaveAsks $f, User $user): LeaveApprovals
{
    ActsInSchool::signedIn($f->school, $user);

    return app(LeaveApprovals::class);
}

/**
 * @param  list<LeaveRequestView>  $views
 * @return list<string>
 */
function viewIds(array $views): array
{
    return array_map(fn (LeaveRequestView $view): string => $view->id, $views);
}

it('lists waiting requests for a decider, never their own, oldest first day first, and nothing without leave.request.decide', function (): void {
    $f = LeaveAsks::school();
    $late = $f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22']);
    $early = $f->ask($f->karma, ['from_date' => '2027-03-15', 'to_date' => '2027-03-15']);
    $pemas = $f->ask($f->principal, ['from_date' => '2027-03-16', 'to_date' => '2027-03-16']);
    $cancelled = $f->ask($f->karma, ['from_date' => '2027-03-12', 'to_date' => '2027-03-12']);
    app(CancelLeave::class)->handle($cancelled);

    expect(viewIds(approvalsAs($f, $f->principal)->waiting()))->toBe([$early->id, $late->id])
        ->and(viewIds(approvalsAs($f, $f->admin)->waiting()))->toBe([$early->id, $pemas->id, $late->id])
        ->and(approvalsAs($f, $f->karma)->waiting())->toBe([]);

    $f->approve($f->admin, $early);
    expect(viewIds(approvalsAs($f, $f->principal)->waiting()))->toBe([$late->id]);
});

it('lists decided requests newest first up to the limit', function (): void {
    $f = LeaveAsks::school();
    $first = $f->ask($f->karma, ['from_date' => '2027-03-15', 'to_date' => '2027-03-15']);
    $second = $f->ask($f->karma, ['from_date' => '2027-03-16', 'to_date' => '2027-03-16']);
    $third = $f->ask($f->karma, ['from_date' => '2027-03-17', 'to_date' => '2027-03-17']);
    $pemas = $f->ask($f->principal, ['from_date' => '2027-03-18', 'to_date' => '2027-03-18']);
    $f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22']);

    $f->approve($f->principal, $second);
    Carbon::setTestNow('2027-03-10 05:00:00');
    $f->reject($f->principal, $first);
    Carbon::setTestNow('2027-03-10 06:00:00');
    $f->approve($f->admin, $third);
    $f->approve($f->admin, $pemas);

    $decided = approvalsAs($f, $f->principal)->decided(2);
    expect(viewIds($decided))->toBe([$third->id, $first->id])
        ->and(array_map(fn (LeaveRequestView $v): array => [$v->status, $v->decidedByName, $v->decidedAt?->toIso8601ZuluString(), $v->decisionNote], $decided))->toBe([
            ['approved', $f->admin->display_name, '2027-03-10T06:00:00Z', null],
            ['rejected', $f->principal->display_name, '2027-03-10T05:00:00Z', 'We are short of staff that week'],
        ])
        ->and(viewIds(approvalsAs($f, $f->principal)->decided(10)))->toBe([$third->id, $first->id, $second->id])
        // The school admin decided Pema's: theirs to see too.
        ->and(viewIds(approvalsAs($f, $f->admin)->decided(10)))->toBe([$pemas->id, $third->id, $first->id, $second->id])
        ->and(approvalsAs($f, $f->karma)->decided(10))->toBe([]);
});

it('finds a request of this school and answers null for another school\'s id', function (): void {
    $f = LeaveAsks::school();
    $request = $f->ask($f->karma);
    ActsInSchool::none();
    $other = School::factory()->create();
    $elsewhere = inSchool($other, fn (): LeaveRequest => LeaveRequest::factory()->create());

    $approvals = approvalsAs($f, $f->principal);
    expect($approvals->find($request->id)?->id)->toBe($request->id)
        ->and($approvals->find(strtoupper($request->id))?->id)->toBe($request->id)
        ->and($approvals->find($elsewhere->id))->toBeNull()
        ->and($approvals->find('not-a-uuid'))->toBeNull()
        ->and($approvals->find((string) Str::uuid7()))->toBeNull()
        // The database is still usable after a bad id.
        ->and($approvals->find($request->id)?->status)->toBe('waiting');

    // Without leave.request.decide it finds nothing, as waiting() and decided() list nothing (L5 review m3, T155):
    // the reason, the balance and who else is away are the deciders' to read.
    expect(approvalsAs($f, $f->karma)->find($request->id))->toBeNull();
    ActsInSchool::none();
    expect(app(LeaveApprovals::class)->find($request->id))->toBeNull();
});

it('decides through the same Actions: the taken line, today\'s mark and the staff member told, with the Action\'s refusals', function (): void {
    $f = LeaveAsks::school();
    $today = $f->ask($f->karma, ['from_date' => '2027-03-10', 'to_date' => '2027-03-11']);
    $later = $f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22']);
    $pemas = $f->ask($f->principal, ['from_date' => '2027-03-16', 'to_date' => '2027-03-16']);

    $view = approvalsAs($f, $f->principal)->decide($today->id, true, 'Get well soon');
    expect([$view->id, $view->status, $view->decidedByName, $view->decisionNote, $view->used])
        ->toBe([$today->id, 'approved', $f->principal->display_name, 'Get well soon', '2'])
        ->and(LeaveLedgerLine::query()->where('leave_request_id', $today->id)->sole()->kind)->toBe(LedgerKind::Taken)
        ->and(StaffAttendanceDay::query()->where('staff_id', $f->karmaStaff->id)->where('date', '2027-03-10')->sole()->only(['status', 'source']))
        ->toBe(['status' => StaffDayStatus::Leave, 'source' => StaffDaySource::LeaveApproval])
        ->and(ChildLeaves::inbox($f->school, 'leave.request_decided'))->toHaveCount(1);

    // A reject with no note is the Action's own refusal; with one it goes through.
    $approvals = approvalsAs($f, $f->principal);
    foreach ([null, '', '  '] as $note) {
        expect(fn () => $approvals->decide($later->id, false, $note))
            ->toThrow(fn (FieldError $e) => expect([$e->field, $e->messageKey])->toBe(['note', 'leave.request.reason_required']));
    }
    expect($approvals->decide($later->id, false, 'Exams that week')->status)->toBe('rejected');

    // Refusals: one's own (403), a decided one (409), one not here (404).
    $refusal = function (Closure $act): array {
        try {
            $act();
        } catch (Problem $e) {
            return [$e->getStatusCode(), $e->problemCode];
        }

        throw new LogicException('Nothing was refused.');
    };
    expect($refusal(fn () => $approvals->decide($pemas->id, true, null)))->toBe([403, 'leave.request.not_yours_to_decide'])
        ->and($refusal(fn () => $approvals->decide($today->id, false, 'Changed my mind')))->toBe([409, 'leave.request.not_waiting'])
        ->and($refusal(fn () => $approvals->decide((string) Str::uuid7(), true, null)))->toBe([404, 'resource.not_found'])
        ->and($refusal(fn () => $approvals->decide('not-a-uuid', true, null)))->toBe([404, 'resource.not_found'])
        ->and($refusal(fn () => approvalsAs($f, $f->karma)->decide($pemas->id, true, null)))->toBe([403, 'leave.request.not_yours_to_decide']);
});

it('fills LeaveRequestView with decimal strings: 1.5 days, entitled, used, waiting and left if approved', function (): void {
    $f = LeaveAsks::school();
    StaffPosition::factory()->create(['staff_id' => $f->karmaStaff->id, 'title' => 'Mathematics facilitator', 'department' => null, 'effective_from' => '2027-01-01']);
    ActsInSchool::signedIn($f->school, $f->admin);
    app(AdjustLeaveBalance::class)->handle($f->karmaStaff, LeaveLedgers::type(LeaveSystemKey::Casual), 2, 'Opening balance');
    // One day taken; half a day and one day waiting; Deki away on the half day.
    $f->approve($f->principal, $f->ask($f->karma, ['from_date' => '2027-03-12', 'to_date' => '2027-03-12']));
    $half = $f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22', 'half_day' => true, 'reason' => 'Doctor']);
    $f->ask($f->karma, ['from_date' => '2027-03-24', 'to_date' => '2027-03-24']);
    $f->ask($f->admin, ['from_date' => '2027-03-22', 'to_date' => '2027-03-23']);
    $twoAndAHalf = $f->ask($f->karma, ['type' => LeaveSystemKey::Medical, 'from_date' => '2027-03-29', 'to_date' => '2027-03-30']);

    $view = approvalsAs($f, $f->principal)->find($half->id);
    expect($view)->toEqual(new LeaveRequestView(
        id: $half->id,
        staffId: $f->karmaStaff->id,
        staffName: 'Karma Dorji',
        position: 'Mathematics facilitator',
        leaveTypeName: 'Casual leave',
        firstDay: $half->from_date,
        lastDay: $half->to_date,
        halfDay: true,
        days: '0.5',
        reason: 'Doctor',
        askedAt: $half->submitted_at ?? throw new LogicException,
        status: 'waiting',
        decidedByName: null,
        decidedAt: null,
        decisionNote: null,
        entitled: '12',
        used: '1',
        waiting: '1.5',
        leftIfApproved: '10.5',
        alsoOnLeave: ['Deki Wangmo'],
    ));
    expect($view?->firstDay->toDateString())->toBe('2027-03-22')
        ->and(approvalsAs($f, $f->principal)->find($twoAndAHalf->id)?->days)->toBe('2');

    // Decided, it no longer waits: what is left is the balance.
    $decided = approvalsAs($f, $f->principal)->decide($half->id, true, null);
    expect([$decided->status, $decided->days, $decided->entitled, $decided->used, $decided->waiting, $decided->leftIfApproved])
        ->toBe(['approved', '0.5', '12', '1.5', '1', '10.5']);
});

it('answers queueKey leave.requests', function (): void {
    $f = LeaveAsks::school();

    expect(approvalsAs($f, $f->principal)->queueKey())->toBe('leave.requests');
});

it('gives approvals.view to exactly the roles that may decide a queue', function (): void {
    $registry = app(PermissionRegistry::class);
    $holders = array_values(array_filter(Role::cases(), fn (Role $role): bool => $registry->allows($role, PermissionRegistry::APPROVALS_VIEW)));
    $deciders = array_values(array_filter(Role::cases(), fn (Role $role): bool => $registry->allows($role, 'leave.request.decide')));

    expect($holders)->toBe([Role::SchoolAdmin, Role::Principal])
        ->and($deciders)->toBe([Role::SchoolAdmin, Role::Principal]);
});
