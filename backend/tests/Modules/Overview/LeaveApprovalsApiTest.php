<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\ApproveLeave;
use App\Modules\Leave\Actions\CancelLeave;
use App\Modules\Leave\Actions\RejectLeave;
use App\Modules\Leave\Approvals\LeaveRequestsQueue;
use App\Modules\Leave\Contracts\LeaveApprovals;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\LedgerKind;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Overview\Actions\DecideLeaveRequest;
use App\Platform\Approvals\Contracts\ApprovalQueue;
use App\Platform\Http\Idempotency\Idempotent;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\ChildLeaves;
use Tests\Support\LeaveAsks;
use Tests\Support\LeaveLedgers;
use Tests\Support\OverviewApi as O;

/*
 * Staff leave approvals in the principal's app (G3): the waiting and decided requests with the balance and who else is
 * away, one request, and approve or reject through Part 2's LeaveApprovals contract only (P38), its refusals passed up
 * with their own codes. On LeaveAsks' school: Wednesday 10 March 2027, 10:00 in Thimphu; Karma Dorji asks, Pema Choden
 * (the principal) and Deki Wangmo (the school admin) decide.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-03-10 04:00:00');
    Mail::fake();
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** How many taken lines the request $requestId has in $f's school. */
function lvaTaken(LeaveAsks $f, string $requestId): int
{
    return inSchool($f->school, fn (): int => LeaveLedgerLine::query()->where('leave_request_id', $requestId)->where('kind', LedgerKind::Taken)->count());
}

it('lists waiting leave requests with balance and who else is on leave those days', function (): void {
    $f = LeaveAsks::school();
    $deki = $f->ask($f->admin, ['from_date' => '2027-03-16', 'to_date' => '2027-03-16', 'reason' => 'Doctor']);
    $karma = $f->ask($f->karma);
    ActsInSchool::none();

    $json = O::leaveRequests($f->school, $f->principal)->assertOk();

    $row = [
        'id' => $karma->id,
        'staff_id' => $f->karmaStaff->id,
        'staff_name' => 'Karma Dorji',
        'position' => null,
        'leave_type' => 'Casual leave',
        'first_day' => '2027-03-15',
        'last_day' => '2027-03-17',
        'half_day' => false,
        'days' => '3',
        'reason' => 'A family wedding',
        'asked_at' => '2027-03-10T04:00:00+00:00',
        'status' => 'waiting',
        'decided_by' => null,
        'decided_at' => null,
        'decision_note' => null,
        'balance' => ['entitled' => '10', 'used' => '0', 'waiting' => '3', 'left_if_approved' => '7'],
        'also_on_leave' => ['Deki Wangmo'],
    ];
    // Oldest first day first: Karma's from the 15th, then Deki's on the 16th.
    expect($json->json('data'))->toHaveCount(2)
        ->and($json->json('data.0'))->toBe($row)
        ->and($json->json('data.1.id'))->toBe($deki->id)
        ->and($json->json('data.1.also_on_leave'))->toBe(['Karma Dorji'])
        ->and($json->json('meta'))->toBe(['next_cursor' => null])
        // status=waiting is the default.
        ->and(O::leaveRequests($f->school, $f->principal, 'waiting')->assertOk()->json('data'))->toBe($json->json('data'));

    // One request: the same row, in `data`.
    expect(O::leaveRequest($f->school, $f->principal, $karma->id)->assertOk()->json('data'))->toBe($row)
        ->and(O::leaveRequest($f->school, $f->principal, strtoupper($karma->id))->assertOk()->json('data.id'))->toBe($karma->id);
    O::leaveRequest($f->school, $f->principal, (string) Str::uuid7())->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    O::leaveRequest($f->school, $f->principal, 'not-a-uuid')->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    O::leaveRequests($f->school, $f->principal, 'everything')->assertUnprocessable()->assertJsonPath('code', 'validation.failed');
});

it('approves with an optional note and rejects only with one; the staff member is told', function (): void {
    $f = LeaveAsks::school();
    $wedding = $f->ask($f->karma);
    $later = $f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22']);
    $last = $f->ask($f->karma, ['from_date' => '2027-03-29', 'to_date' => '2027-03-29']);
    ActsInSchool::none();

    $approved = O::decideLeave($f->school, $f->principal, $wedding->id, true, ['note' => 'Enjoy the wedding'])->assertOk();
    expect($approved->json('data.id'))->toBe($wedding->id)
        ->and($approved->json('data.status'))->toBe('approved')
        ->and($approved->json('data.decided_by'))->toBe('Pema Choden')
        ->and($approved->json('data.decided_at'))->toBe('2027-03-10T04:00:00+00:00')
        ->and($approved->json('data.decision_note'))->toBe('Enjoy the wedding')
        ->and($approved->json('data.balance'))->toBe(['entitled' => '10', 'used' => '3', 'waiting' => '2', 'left_if_approved' => '7'])
        ->and(lvaTaken($f, $wedding->id))->toBe(1)
        ->and(ChildLeaves::inbox($f->school, 'leave.request_decided'))->toHaveCount(1);

    // The note is optional on an approve, at most 500 characters; a note that is not text is told so, not "too long".
    O::decideLeave($f->school, $f->principal, $later->id, true, ['note' => str_repeat('a', 501)])
        ->assertUnprocessable()->assertJsonPath('code', 'validation.failed')->assertJsonPath('errors.note.0', 'Keep the note to 500 characters or fewer.');
    $notText = O::decideLeave($f->school, $f->principal, $later->id, true, ['note' => ['a']])->assertUnprocessable()->json('errors.note.0');
    expect(is_string($notText) && $notText !== '' && $notText !== 'Keep the note to 500 characters or fewer.')->toBeTrue();

    // A reject needs a reason that is not blank, at most 500 characters: the web's own rule (Phase G review M8).
    Carbon::setTestNow('2027-03-10 05:00:00');
    foreach ([[], ['note' => null], ['note' => ''], ['note' => '   '], ['note' => str_repeat('a', 501)]] as $body) {
        O::decideLeave($f->school, $f->principal, $later->id, false, $body)
            ->assertUnprocessable()->assertJsonPath('code', 'validation.failed')
            ->assertJsonPath('errors.note.0', 'Please give a reason, up to 500 characters.');
    }
    // Two letters are enough, as on the web.
    $rejected = O::decideLeave($f->school, $f->principal, $later->id, false, ['note' => 'No'])->assertOk();
    expect($rejected->json('data.status'))->toBe('rejected')
        ->and($rejected->json('data.decision_note'))->toBe('No')
        ->and(lvaTaken($f, $later->id))->toBe(0)
        ->and(ChildLeaves::inbox($f->school, 'leave.request_decided'))->toHaveCount(2);

    Carbon::setTestNow('2027-03-10 06:00:00');
    expect(O::decideLeave($f->school, $f->principal, $last->id, true)->assertOk()->json('data.decision_note'))->toBeNull();

    // Decided: newest decision first; nothing left waiting.
    expect(O::leaveRequests($f->school, $f->principal, 'decided')->assertOk()->collect('data')->pluck('id')->all())->toBe([$last->id, $later->id, $wedding->id])
        ->and(O::leaveRequests($f->school, $f->principal)->assertOk()->json('data'))->toBe([]);
});

it('replays an approve sent twice with the same Idempotency-Key', function (): void {
    $f = LeaveAsks::school();
    $wedding = $f->ask($f->karma);
    ActsInSchool::none();
    $key = (string) Str::uuid7();

    $first = O::decideLeave($f->school, $f->principal, $wedding->id, true, ['note' => 'Enjoy'], $key)->assertOk();
    $second = O::decideLeave($f->school, $f->principal, $wedding->id, true, ['note' => 'Enjoy'], $key)->assertOk()
        ->assertHeader(Idempotent::REPLAY_HEADER, 'true');

    expect($second->json())->toBe($first->json())
        ->and(lvaTaken($f, $wedding->id))->toBe(1)
        ->and(ChildLeaves::inbox($f->school, 'leave.request_decided'))->toHaveCount(1);

    // A new key is a new decision, refused by Part 2: it is decided already.
    O::decideLeave($f->school, $f->principal, $wedding->id, true, ['note' => 'Enjoy'])
        ->assertStatus(409)->assertJsonPath('code', 'leave.request.not_waiting');
});

it('passes up Part 2\'s refusal of a request no longer waiting', function (): void {
    $f = LeaveAsks::school();
    $approved = $f->approve($f->admin, $f->ask($f->karma));
    $cancelled = $f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22']);
    app(CancelLeave::class)->handle($cancelled);
    $pemas = $f->ask($f->principal, ['from_date' => '2027-03-24', 'to_date' => '2027-03-24']);
    ActsInSchool::none();

    O::decideLeave($f->school, $f->principal, $approved->id, true)->assertStatus(409)->assertJsonPath('code', 'leave.request.not_waiting');
    O::decideLeave($f->school, $f->principal, $cancelled->id, false, ['note' => 'Too late'])->assertStatus(409)->assertJsonPath('code', 'leave.request.not_waiting');
    // Her own request, reached by its id: Part 2's 403.
    O::decideLeave($f->school, $f->principal, $pemas->id, true)->assertForbidden()->assertJsonPath('code', 'leave.request.not_yours_to_decide');
    O::decideLeave($f->school, $f->principal, (string) Str::uuid7(), true)->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    O::decideLeave($f->school, $f->principal, 'not-a-uuid', false, ['note' => 'Who is this'])->assertNotFound()->assertJsonPath('code', 'resource.not_found');

    expect(inSchool($f->school, fn (): string => $pemas->refresh()->status->value))->toBe('waiting');
});

it('passes up Part 2\'s refusal of more days than the balance left (G3 review Minor 4)', function (): void {
    $f = LeaveAsks::school();
    $wedding = $f->ask($f->karma);
    // An older request of 9 days, made before the asking rules held it to the balance, approved first: 1 day is left
    // for a 3 day request (as Part 2's DecideLeaveTest).
    ActsInSchool::signedIn($f->school, $f->admin);
    LeaveLedgers::approve(LeaveLedgers::waiting($f->karmaStaff, LeaveSystemKey::Casual, '2027-04-05', '2027-04-15', 9, 2027));
    ActsInSchool::none();

    O::decideLeave($f->school, $f->principal, $wedding->id, true)->assertStatus(409)->assertJsonPath('code', 'leave.request.over_balance');
    expect(lvaTaken($f, $wedding->id))->toBe(0)
        ->and(inSchool($f->school, fn (): string => $wedding->refresh()->status->value))->toBe('waiting');
});

it('answers 404 for another school\'s request and 422 with no id: the id is in the query or body, so the route walkers cannot probe it (P140)', function (): void {
    $f = LeaveAsks::school();
    ActsInSchool::none();
    $other = School::factory()->create();
    $elsewhere = inSchool($other, fn (): LeaveRequest => LeaveRequest::factory()->create());

    O::leaveRequest($f->school, $f->principal, $elsewhere->id)->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    O::decideLeave($f->school, $f->principal, $elsewhere->id, true)->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    O::decideLeave($f->school, $f->principal, $elsewhere->id, false, ['note' => 'Not ours'])->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    expect(inSchool($other, fn (): string => $elsewhere->refresh()->status->value))->toBe('waiting');

    O::leaveRequest($f->school, $f->principal, '')->assertUnprocessable()->assertJsonStructure(['errors' => ['id']]);
    O::decideLeave($f->school, $f->principal, '', true)->assertUnprocessable()->assertJsonStructure(['errors' => ['request_id']]);
});

it('refuses a user without leave.request.decide and never lists their own request', function (): void {
    $f = LeaveAsks::school();
    $karmas = $f->ask($f->karma);
    $pemas = $f->ask($f->principal, ['from_date' => '2027-03-24', 'to_date' => '2027-03-24']);
    ActsInSchool::none();

    O::leaveRequests($f->school, $f->karma)->assertForbidden();
    O::leaveRequests($f->school, $f->karma, 'decided')->assertForbidden();
    O::leaveRequest($f->school, $f->karma, $karmas->id)->assertForbidden();
    O::decideLeave($f->school, $f->karma, $pemas->id, true)->assertForbidden();
    O::decideLeave($f->school, $f->karma, $pemas->id, false, ['note' => 'Not today'])->assertForbidden();

    // Pema's own request waits for Deki, never for her.
    expect(O::leaveRequests($f->school, $f->principal)->assertOk()->collect('data')->pluck('id')->all())->toBe([$karmas->id])
        ->and(O::leaveRequests($f->school, $f->admin)->assertOk()->collect('data')->pluck('id')->all())->toBe([$karmas->id, $pemas->id]);

    // The decides share Part 2's allowance of leave writes a person (P132).
    foreach (['approve', 'reject'] as $verb) {
        $route = Route::getRoutes()->match(request()->create("/api/v1/schools/{$f->school->id}/overview/leave-requests/{$verb}", 'POST'));
        expect($route->gatherMiddleware())->toContain('throttle:leave.writes', 'idempotent', 'can:leave.request.decide');
    }
});

it('counts waiting leave in the approvals summary and today, and drops Part 2\'s own queue from the list', function (): void {
    $f = LeaveAsks::school();
    $wedding = $f->ask($f->karma);
    ActsInSchool::none();

    $json = O::approvals($f->school, $f->principal)->assertOk();
    $queues = $json->collect('queues');

    expect($json->json('leave_requests'))->toBe(['waiting' => 1])
        ->and($queues->pluck('key')->all())->not->toContain('leave.requests')
        // No other queue is open here (no fees or ledger), so today's figure is the waiting leave, counted once:
        // Part 2's queue counts the same request and is left out (P133).
        ->and($queues->all())->toBe([])
        ->and(O::today($f->school, $f->principal)->assertOk()->json('approvals_waiting'))->toBe(1);

    O::decideLeave($f->school, $f->principal, $wedding->id, true)->assertOk();

    expect(O::approvals($f->school, $f->principal)->assertOk()->json('leave_requests'))->toBe(['waiting' => 0])
        ->and(O::today($f->school, $f->principal)->assertOk()->json('approvals_waiting'))->toBe(0);
});

it('answers 0 waiting leave when the leave queue\'s count fails, without counting again (Phase G review M1)', function (): void {
    $f = LeaveAsks::school();
    $f->ask($f->karma);
    ActsInSchool::none();
    Exceptions::fake();
    // Part 2's leave queue fails to count, as mid-migration (InboxTest fakes a failed queue the same way).
    app()->bind(LeaveRequestsQueue::class, fn (): ApprovalQueue => new class implements ApprovalQueue
    {
        public function key(): string
        {
            return 'leave.requests';
        }

        public function label(): string
        {
            return 'Leave requests';
        }

        public function permission(): string
        {
            return 'leave.request.decide';
        }

        public function count(): int
        {
            throw new RuntimeException('relation "leave_requests" does not exist');
        }

        public function url(): string
        {
            return 'leave.approvals';
        }
    });

    // One request waits, but the failed count is not run again another way: 0, and the answers still open.
    expect(O::approvals($f->school, $f->principal)->assertOk()->json('leave_requests'))->toBe(['waiting' => 0])
        ->and(O::today($f->school, $f->principal)->assertOk()->json('approvals_waiting'))->toBe(0);
    Exceptions::assertReported(RuntimeException::class);
});

it('answers 0 waiting leave to a holder of approvals.view who may not decide leave (Phase G review M1)', function (): void {
    $f = LeaveAsks::school();
    $f->ask($f->karma);
    ActsInSchool::none();
    $viewer = O::customRole($f->school, 'sonam@example.com', 'Sonam Tobgay', ['approvals.view']);

    expect(O::approvals($f->school, $viewer)->assertOk()->json())->toBe(['leave_requests' => ['waiting' => 0], 'queues' => []]);
});

it('keeps every leave route under the one noun leave-requests (P141)', function (): void {
    $f = LeaveAsks::school();
    $wedding = $f->ask($f->karma);
    ActsInSchool::none();

    $paths = collect(Route::getRoutes()->getRoutes())->map(fn ($route): string => $route->uri())
        ->filter(fn (string $uri): bool => str_starts_with($uri, 'api/v1/schools/{school}/overview/leave'))->sort()->values()->all();
    expect($paths)->toBe([
        'api/v1/schools/{school}/overview/leave-requests',
        'api/v1/schools/{school}/overview/leave-requests/approve',
        'api/v1/schools/{school}/overview/leave-requests/reject',
        'api/v1/schools/{school}/overview/leave-requests/show',
    ]);

    O::leaveRequest($f->school, $f->principal, $wedding->id)->assertOk()->assertJsonPath('data.id', $wedding->id);
});

it('takes the longest note from Part 2\'s contract, the limit Part 2 itself checks (P142)', function (): void {
    expect(DecideLeaveRequest::NOTE_MAX)->toBe(LeaveApprovals::NOTE_MAX)
        ->and(LeaveApprovals::NOTE_MAX)->toBe(ApproveLeave::NOTE_MAX)
        ->and(LeaveApprovals::NOTE_MAX)->toBe(RejectLeave::REASON_MAX);
});

it('names no Leave class under Overview\\Http', function (): void {
    $files = File::allFiles(app_path('Modules/Overview/Http'));

    expect($files)->not->toBe([]);
    foreach ($files as $file) {
        expect($file->getContents())->not->toContain('App\\Modules\\Leave');
    }
});
