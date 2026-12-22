<?php

declare(strict_types=1);

use App\Modules\Leave\Models\LeaveRequest;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\OverviewApi as O;

/*
 * What waits for the principal's decision, in the app (G1): the approvals inbox's queues they may decide, each with how
 * many wait (never their own) and the web page that decides them. Leave requests are counted apart (G3,
 * LeaveApprovalsApiTest).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeeDues::school() with a principal, a user who is both accountant and principal, and two concessions waiting: one
 * proposed by the accountant for Pema, one by the accountant-principal for Karma. Nobody is left signed in.
 *
 * @return array{school: School, accountant: User, principal: User, both: User}
 */
function ovaSchool(): array
{
    ['school' => $school, 'accountant' => $accountant, 'section' => $section] = FeeDues::school();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $principal = FeeConcessions::userWith($school, Role::Principal);
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);

    ActsInSchool::signedIn($school, $accountant);
    FeeConcessions::propose($pema);
    ActsInSchool::signedIn($school, $both);
    FeeConcessions::propose($karma);
    ActsInSchool::none();

    return ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'both' => $both];
}

/**
 * The queues of an approvals answer, by key.
 *
 * @return array<string, array<string, mixed>>
 */
function ovaQueues(mixed $json): array
{
    $queues = [];
    foreach (is_array($json) && is_array($json['queues'] ?? null) ? $json['queues'] : [] as $queue) {
        if (is_array($queue) && is_string($queue['key'] ?? null)) {
            $queues[$queue['key']] = array_filter($queue, is_string(...), ARRAY_FILTER_USE_KEY);
        }
    }

    return $queues;
}

it('lists the queues waiting for the principal with their counts and web links', function (): void {
    $f = ovaSchool();

    $json = O::approvals($f['school'], $f['principal'])->assertOk();
    $queues = ovaQueues($json->json());

    expect($json->json('leave_requests'))->toBe(['waiting' => 0])
        ->and($json->collect()->keys()->all())->toBe(['leave_requests', 'queues'])
        // Payables is off here, so its bills queue is not listed. Part 2's leave queue is not listed either: the app
        // decides leave itself and counts it in leave_requests (G3, P30, P127).
        ->and(array_keys($queues))->toBe(['fees.concessions', 'fees.adjustments', 'fees.refunds', 'fees.deposit_releases', 'ledger.journals', 'ledger.budgets'])
        ->and($queues['fees.concessions'])->toBe([
            'key' => 'fees.concessions',
            'label' => 'Concessions',
            'count' => 2,
            'web_url' => route('fees.approvals', ['school' => $f['school']]),
        ])
        ->and($queues['fees.adjustments']['count'])->toBe(0)
        ->and($queues['fees.refunds']['count'])->toBe(0)
        // The today screen's figure is the same sum.
        ->and(O::today($f['school'], $f['principal'])->assertOk()->json('approvals_waiting'))->toBe(2);
});

it('lists nothing a user may not decide', function (): void {
    $f = ovaSchool();

    // The accountant-principal never counts their own proposal.
    expect(ovaQueues(O::approvals($f['school'], $f['both'])->assertOk()->json())['fees.concessions']['count'])->toBe(1);

    // The accountant decides nothing, and a facilitator neither.
    O::approvals($f['school'], $f['accountant'])->assertForbidden();
    O::approvals($f['school'], ActsInSchool::userWithRole($f['school'], Role::Facilitator))->assertForbidden();
});

it('sums the queues and the waiting leave in today, counting each once (Phase G review M2)', function (): void {
    $f = ovaSchool();
    // A staff member's leave request, asked by them, waits for the principal too.
    inSchool($f['school'], fn (): LeaveRequest => LeaveRequest::factory()->create(['submitted_by_user_id' => $f['accountant']->id]));

    $json = O::approvals($f['school'], $f['principal'])->assertOk();

    expect($json->json('leave_requests'))->toBe(['waiting' => 1])
        ->and(array_keys(ovaQueues($json->json())))->not->toContain('leave.requests')
        ->and(ovaQueues($json->json())['fees.concessions']['count'])->toBe(2)
        // Two concessions and one leave request.
        ->and(O::today($f['school'], $f['principal'])->assertOk()->json('approvals_waiting'))->toBe(3);
});
