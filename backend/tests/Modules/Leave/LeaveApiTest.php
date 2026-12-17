<?php

declare(strict_types=1);

use App\Modules\Leave\Actions\ArchiveLeaveType;
use App\Modules\Leave\Contracts\LeaveApprovals;
use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\Livewire\Requests\Index as RequestsIndex;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\AccessContext;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Pest\TestSuite;
use Tests\Support\ActsInSchool;
use Tests\Support\ChildLeaves;
use Tests\Support\LeaveAsks;
use Tests\Support\LeaveLedgers;
use Tests\TestCase;

/*
 * A staff member's own leave from the app (plan L4): the types, their balances, their requests, asking and
 * cancelling. The clock is Wednesday 10 March 2027, 10:00 in Thimphu; leave year 2027 is granted.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-03-10 04:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** The app as $user: signed in by token, with no school, access or header left from before. */
function leaveApp(User $user): TestCase
{
    Auth::forgetGuards();
    app()->forgetInstance(AccessContext::class);
    app(CurrentSchool::class)->clear();
    Sanctum::actingAs($user);
    $test = TestSuite::getInstance()->test;

    return $test instanceof TestCase ? $test->flushHeaders() : throw new LogicException('Only inside a running test.');
}

/**
 * A request's body: casual leave on Monday 15 to Wednesday 17 March, unless $input says otherwise.
 *
 * @param  array<string, mixed>  $input
 * @return array<string, mixed>
 */
function leaveBody(LeaveAsks $f, array $input = []): array
{
    return [
        'leave_type_id' => inSchool($f->school, fn (): string => LeaveLedgers::type(LeaveSystemKey::Casual)->id),
        'from_date' => '2027-03-15',
        'to_date' => '2027-03-17',
        'reason' => 'A family wedding',
        ...$input,
    ];
}

it('lists types, my balances and my requests newest first, and nothing of another staff member', function (): void {
    $f = LeaveAsks::school();
    $older = $f->ask($f->karma);
    $newer = $f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22', 'half_day' => true, 'reason' => 'Doctor']);
    $pemas = $f->ask($f->principal, ['type' => LeaveSystemKey::Medical]);
    ActsInSchool::signedIn($f->school, $f->admin);
    app(ArchiveLeaveType::class)->handle(LeaveLedgers::type(LeaveSystemKey::Paternity));
    $types = inSchool($f->school, fn (): array => array_map(fn (LeaveSystemKey $key): string => LeaveLedgers::type($key)->id, LeaveSystemKey::cases()));
    ActsInSchool::none();
    $base = "/api/v1/schools/{$f->school->id}/leave";

    // The types to ask for, in the school's order; an archived one is not offered.
    leaveApp($f->karma)->getJson("{$base}/types")->assertOk()->assertExactJson(['data' => [
        ['id' => $types[0], 'name' => 'Casual leave', 'is_paid' => true, 'counting' => 'school_days'],
        ['id' => $types[1], 'name' => 'Medical leave', 'is_paid' => true, 'counting' => 'school_days'],
        ['id' => $types[2], 'name' => 'Earned leave', 'is_paid' => true, 'counting' => 'school_days'],
        ['id' => $types[4], 'name' => 'Maternity leave', 'is_paid' => true, 'counting' => 'calendar_days'],
    ]]);

    // My balances this year: every field, the waiting days held back. Whole days are JSON integers, halves decimals.
    $balances = leaveApp($f->karma)->getJson("{$base}/balances")->assertOk();
    expect($balances->json('data.year'))->toBe(2027)
        ->and($balances->json('data.from'))->toBe('2027-01-01')
        ->and($balances->json('data.to'))->toBe('2027-12-31')
        ->and($balances->json('data.types.0'))->toBe([
            'type_id' => $types[0], 'type_name' => 'Casual leave', 'is_paid' => true, 'counting' => 'school_days', 'year' => 2027,
            'granted' => 10, 'carried_forward' => 0, 'carried_out' => 0, 'adjusted' => 0, 'taken' => 0, 'lapsed' => 0,
            'balance' => 10, 'waiting' => 3.5, 'available' => 6.5, 'opened' => true,
        ])
        // Paternity leave, archived, keeps its days of this year in the list (T116), though it is no longer offered.
        ->and($balances->json('data.types.*.type_name'))->toBe(['Casual leave', 'Medical leave', 'Earned leave', 'Paternity leave', 'Maternity leave'])
        ->and($balances->json('data.types.1.waiting'))->toBe(0);
    // Another year: not opened yet. Not a year: refused.
    $next = leaveApp($f->karma)->getJson("{$base}/balances?year=2028")->assertOk();
    expect([$next->json('data.year'), $next->json('data.from'), $next->json('data.types.0.opened'), $next->json('data.types.0.balance')])->toBe([2028, '2028-01-01', false, 0]);
    leaveApp($f->karma)->getJson("{$base}/balances?year=next")->assertStatus(422)->assertJsonPath('code', 'validation.failed');

    // My requests, newest first; Pema's are not mine.
    $list = leaveApp($f->karma)->getJson("{$base}/requests")->assertOk();
    expect($list->json('data.*.id'))->toBe([$newer->id, $older->id])
        ->and($list->json('meta.next_cursor'))->toBeNull()
        ->and($list->json('data.0'))->toBe([
            'id' => $newer->id, 'type' => ['id' => $types[0], 'name' => 'Casual leave'],
            'from_date' => '2027-03-22', 'to_date' => '2027-03-22', 'half_day' => true, 'days' => 0.5, 'reason' => 'Doctor',
            'status' => 'waiting', 'asked_at' => '2027-03-10T04:00:00Z', 'decided_at' => null, 'decided_by' => null, 'decision_note' => null,
        ]);
    leaveApp($f->karma)->getJson("{$base}/requests?limit=1")->assertOk()->assertJsonPath('data.*.id', [$newer->id]);

    leaveApp($f->karma)->getJson("{$base}/requests/{$older->id}")->assertOk()->assertJsonPath('data.days', 3)->assertJsonPath('data.status', 'waiting');
    leaveApp($f->karma)->getJson("{$base}/requests/{$pemas->id}")->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    leaveApp($f->principal)->getJson("{$base}/requests")->assertOk()->assertJsonPath('data.*.id', [$pemas->id]);

    // Decided: who decided and when.
    inSchool($f->school, function () use ($older, $f): void {
        ActsInSchool::signedIn($f->school, $f->principal);
        LeaveLedgers::approve($older);
    });
    ActsInSchool::none();
    leaveApp($f->karma)->getJson("{$base}/requests/{$older->id}")->assertOk()
        ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.decided_at', '2027-03-10T04:00:00Z')
        ->assertJsonPath('data.decided_by', 'Pema Choden');
});

it('repeats a create with the same id as the same request', function (): void {
    $f = LeaveAsks::school();
    ActsInSchool::none();
    $url = "/api/v1/schools/{$f->school->id}/leave/requests";
    $id = strtolower((string) Str::uuid7());

    $created = leaveApp($f->karma)->postJson($url, leaveBody($f, ['id' => $id]))->assertCreated()
        ->assertJsonPath('data.id', $id)->assertJsonPath('data.days', 3)->assertJsonPath('data.status', 'waiting');
    // The same id, another body: the stored request, unchanged.
    $again = leaveApp($f->karma)->postJson($url, leaveBody($f, ['id' => $id, 'from_date' => '2027-03-22', 'to_date' => '2027-03-22']))->assertOk();
    expect($again->json())->toBe($created->json())
        ->and(inSchool($f->school, fn (): int => LeaveRequest::query()->count()))->toBe(1);

    // Another staff member's id is not theirs.
    leaveApp($f->principal)->postJson($url, leaveBody($f, ['id' => $id]))->assertStatus(409)->assertJsonPath('code', 'resource.id_conflict');

    // With no id the server makes one; refusals and the reason come back as problems.
    leaveApp($f->karma)->postJson($url, leaveBody($f, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22']))->assertCreated();
    leaveApp($f->karma)->postJson($url, leaveBody($f, ['from_date' => '2027-03-23', 'to_date' => '2027-03-31']))->assertStatus(409)
        ->assertJsonPath('code', 'leave.request.over_balance')
        ->assertJsonPath('detail', 'This is 7 days, but you have 6 days of casual leave left after your waiting requests.');
    leaveApp($f->karma)->postJson($url, leaveBody($f, ['reason' => ' ']))->assertStatus(422)->assertJsonPath('errors.reason', ['Please give a short reason.']);
    leaveApp($f->karma)->postJson($url, leaveBody($f, ['from_date' => '2027-03-17', 'to_date' => '2027-03-15', 'id' => (string) Str::uuid7()]))->assertStatus(422)
        ->assertJsonPath('code', 'leave.request.dates_reversed');
});

it('needs Idempotency-Key to cancel and replays the stored answer', function (): void {
    $f = LeaveAsks::school();
    $request = $f->ask($f->karma);
    $pemas = $f->ask($f->principal, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22']);
    ActsInSchool::none();
    $url = "/api/v1/schools/{$f->school->id}/leave/requests/{$request->id}/cancel";

    leaveApp($f->karma)->postJson($url)->assertStatus(400)->assertJsonPath('code', 'request.idempotency_key_missing');

    $key = (string) Str::uuid7();
    $cancelled = leaveApp($f->karma)->withHeader('Idempotency-Key', $key)->postJson($url)->assertOk()
        ->assertJsonPath('data.id', $request->id)->assertJsonPath('data.status', 'cancelled');
    $replay = leaveApp($f->karma)->withHeader('Idempotency-Key', $key)->postJson($url)->assertOk()->assertHeader('Idempotent-Replay', 'true');
    expect($replay->json())->toBe($cancelled->json())
        ->and(inSchool($f->school, fn (): LeaveRequestStatus => LeaveRequest::query()->findOrFail($request->id)->status))->toBe(LeaveRequestStatus::Cancelled);

    // A new key: already cancelled. Someone else's request: not found.
    leaveApp($f->karma)->withHeader('Idempotency-Key', (string) Str::uuid7())->postJson($url)->assertStatus(409)->assertJsonPath('code', 'leave.request.not_waiting');
    leaveApp($f->karma)->withHeader('Idempotency-Key', (string) Str::uuid7())->postJson("/api/v1/schools/{$f->school->id}/leave/requests/{$pemas->id}/cancel")
        ->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    expect(inSchool($f->school, fn (): LeaveRequestStatus => LeaveRequest::query()->findOrFail($pemas->id)->status))->toBe(LeaveRequestStatus::Waiting);
});

it('documents every route in the committed OpenAPI file', function (): void {
    /** @var array{paths: array<string, array<string, array<mixed>>>} $spec */
    $spec = json_decode((string) file_get_contents(base_path('../docs/api/openapi-v1.json')), true, flags: JSON_THROW_ON_ERROR);
    $codes = fn (string $path, string $method, int $status): array => (array) data_get($spec['paths'][$path][$method] ?? [], "responses.{$status}.content.application/problem+json.schema.properties.code.enum", []);

    $base = '/v1/schools/{school}/leave';
    foreach ([['get', '/types'], ['get', '/balances'], ['get', '/requests'], ['post', '/requests'], ['get', '/requests/{request}'], ['post', '/requests/{request}/cancel']] as [$method, $path]) {
        expect($spec['paths'][$base.$path][$method] ?? null)->toBeArray("{$method} {$path} is not documented");
    }

    expect($codes("{$base}/requests", 'post', 409))->toContain('leave.request.year_not_open', 'leave.request.overlaps', 'leave.request.over_balance', 'leave.request.no_approver', 'resource.id_conflict')
        ->and($codes("{$base}/requests", 'post', 422))->toContain('leave.type_unavailable', 'leave.request.dates_reversed', 'leave.request.no_school_day', 'leave.request.outside_leave_year', 'leave.request.too_long', 'leave.request.half_day_single_day', 'validation.failed')
        ->and($codes("{$base}/requests", 'post', 403))->toContain('leave.not_staff')
        ->and($codes("{$base}/requests/{request}/cancel", 'post', 409))->toContain('leave.request.not_waiting')
        ->and($codes("{$base}/requests/{request}/cancel", 'post', 400))->toContain('request.idempotency_key_missing');
});

it('names the decider by their staff record here, never the sign-in name, and the office when they have none (review Minor 8)', function (): void {
    $f = LeaveAsks::school();
    // Pema's account was made from her phone, before her record had a name: its display name is the number.
    $f->principal->forceFill(['display_name' => '+97517123456'])->save();
    $f->admin->forceFill(['display_name' => 'deki@example.com'])->save();
    $first = $f->approve($f->principal, $f->ask($f->karma, ['from_date' => '2027-03-15', 'to_date' => '2027-03-15']));
    $second = $f->reject($f->admin, $f->ask($f->karma, ['from_date' => '2027-03-22', 'to_date' => '2027-03-22']));
    $base = "/api/v1/schools/{$f->school->id}/leave";

    // The approvals contract, the requests screen, the notice and the app all read the staff record's name.
    ActsInSchool::signedIn($f->school, $f->principal);
    expect(app(LeaveApprovals::class)->find($first->id)?->decidedByName)->toBe('Pema Choden');
    Livewire::withQueryParams(['tab' => 'decided'])->test(RequestsIndex::class)->assertSee('Pema Choden')->assertDontSee('+97517123456')->assertDontSee('deki@example.com');
    expect(array_column(ChildLeaves::inbox($f->school, 'leave.request_decided'), 3))->each->not->toContain('+97517123456')
        ->and(ChildLeaves::inbox($f->school, 'leave.request_decided')[0][3])->toContain('approved by Pema Choden.')
        ->and(ChildLeaves::inbox($f->school, 'leave.request_decided')[1][3])->toContain('not approved by Deki Wangmo.');
    ActsInSchool::none();
    leaveApp($f->karma)->getJson("{$base}/requests/{$first->id}")->assertOk()->assertJsonPath('data.decided_by', 'Pema Choden');
    $list = leaveApp($f->karma)->getJson("{$base}/requests")->assertOk();
    expect($list->json('data.*.decided_by'))->toBe(['Deki Wangmo', 'Pema Choden']);

    // Pema's record is archived later: no record of hers holds here any more, so the decision is the office's.
    inSchool($f->school, fn () => Staff::query()->whereKey($f->principalStaff->id)->update(['archived_at' => now()]));
    ActsInSchool::none();
    // A new request reads names afresh (the test's requests share one application, so its scoped names are forgotten here).
    app()->forgetScopedInstances();
    leaveApp($f->karma)->getJson("{$base}/requests/{$first->id}")->assertOk()->assertJsonPath('data.decided_by', 'The office');
    leaveApp($f->karma)->getJson("{$base}/requests/{$second->id}")->assertOk()->assertJsonPath('data.decided_by', 'Deki Wangmo');
});

it('limits each person to 30 leave writes a minute: check-in, ask and cancel share one allowance (review Minor 9, T225)', function (): void {
    $f = LeaveAsks::school();
    ActsInSchool::none();
    $school = "/api/v1/schools/{$f->school->id}";

    for ($i = 0; $i < 30; $i++) {
        leaveApp($f->karma)->postJson("{$school}/staff-attendance/check-in")->assertOk();
    }
    leaveApp($f->karma)->postJson("{$school}/staff-attendance/check-in")->assertStatus(429)
        ->assertJsonPath('code', 'auth.too_many_requests')->assertHeader('Retry-After');
    leaveApp($f->karma)->postJson("{$school}/leave/requests", ['id' => (string) Str::uuid7(), ...leaveBody($f)])->assertStatus(429);
    leaveApp($f->karma)->withHeader('Idempotency-Key', (string) Str::uuid7())->postJson("{$school}/leave/requests/".Str::uuid7().'/cancel')->assertStatus(429);
    // Reading is not limited, and the allowance is Karma's alone.
    leaveApp($f->karma)->getJson("{$school}/leave/requests")->assertOk();
    leaveApp($f->principal)->postJson("{$school}/staff-attendance/check-in")->assertOk();

    // A minute later, Karma may write again.
    Carbon::setTestNow('2027-03-10 04:01:01');
    leaveApp($f->karma)->postJson("{$school}/staff-attendance/check-in")->assertOk();
});
