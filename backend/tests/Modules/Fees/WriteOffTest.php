<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ApproveAdjustmentRequest;
use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\RejectAdjustmentRequest;
use App\Modules\Fees\Actions\RequestWriteOff;
use App\Modules\Fees\Actions\WriteOffCharge;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\People\Models\Enrolment;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeConcessions;
use Tests\Support\FeePayments;
use Tests\Support\LedgerChart;
use Tests\Support\Money\ChecksBooksAfterEach;

/*
 * Writing off a debt (design 3.6, 6.3, D26): the accountant asks, the principal approves, never the maker (D34), and
 * the approval writes the adjustment and posts P5 to Bad debts written off. A request is decided once and never
 * changes; a charge waits for one decision at a time.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeeCancellations::school() with Pema's March tuition charged in October.
 *
 * @return array{school: School, accountant: User, principal: User, pema: Enrolment, march: FeeCharge}
 */
function woSchool(): array
{
    $setup = FeeCancellations::school();
    FeeCancellations::generateOn($setup['pema'], '2026-03-01');

    return $setup + ['march' => FeeCharge::query()->sole()];
}

function woRequest(FeeCharge $charge, int $ngultrum = 14_000, string $reason = 'The family has left the country', ?string $id = null): FeeAdjustmentRequest
{
    return app(RequestWriteOff::class)->handle($charge, Money::ngultrum($ngultrum), $reason, $id);
}

it('a write-off needs the principal', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema, 'march' => $march] = woSchool();

    // Asking writes the request only.
    $request = woRequest($march);
    expect([$request->kind, $request->status, $request->amount->format(), $request->submitted_by_user_id])->toBe([AdjustmentKind::WriteOff, AdjustmentRequestStatus::Submitted, 'Nu. 14,000.00', $accountant->id])
        ->and(FeeChargeAdjustment::query()->count())->toBe(0)
        // The accountant holds no fees.writeoff.approve.
        ->and(refusedWith(fn () => app(ApproveAdjustmentRequest::class)->handle($request)))->toBe('decision|'.ApprovalRefused::PERMISSION);

    FeeCancellations::approve($school, $request, $principal, $accountant);

    // The write-off: the request's own, by the principal, today; P5 debits Bad debts and credits the student.
    $writeOff = FeeChargeAdjustment::query()->sole();
    $journal = app(SourceJournals::class)->journal('fees.adjustment', $writeOff->id, 'applied');
    expect([$writeOff->kind, $writeOff->amount->format(), $writeOff->fee_adjustment_request_id, $writeOff->by_user_id, $writeOff->effective_on->toDateString()])
        ->toBe([AdjustmentKind::WriteOff, 'Nu. 14,000.00', $request->id, $principal->id, '2026-11-15'])
        ->and(JournalLine::query()->where('journal_id', $journal?->id)->orderBy('line_no')->get()->map(fn (JournalLine $line): array => [$line->account_id, $line->debit_amount->chhetrum, $line->credit_amount->chhetrum, $line->party_id])->all())
        ->toBe([[LedgerChart::account('5500')->id, 1_400_000, 0, null], [LedgerChart::account('1200')->id, 0, 1_400_000, $pema->student_id]])
        ->and(Outstanding::of([$march])[$march->id]->format())->toBe('Nu. 0.00')
        ->and(app(PartyBalances::class)->balance('fees.receivable', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 0.00')
        ->and($request->refresh()->status)->toBe(AdjustmentRequestStatus::Approved)
        ->and(AuditEvent::query()->where('action', WriteOffCharge::AUDIT)->sole()->after)->toMatchArray(['amount' => 1_400_000, 'request_id' => $request->id]);

    // Only fees.writeoff.request asks: the principal, a facilitator and support cannot.
    foreach ([Role::Principal, Role::Facilitator] as $role) {
        ActsInSchool::none();
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(fn () => woRequest($march, 1))->toThrow(AuthorizationException::class);
    }
});

it('the maker cannot approve their own write-off', function (): void {
    ['school' => $school, 'march' => $march] = woSchool();

    // Someone who is both accountant and principal asks, and may not approve it (D34); another principal may.
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);
    ActsInSchool::signedIn($school, $both);
    $request = woRequest($march);
    expect(refusedWith(fn () => app(ApproveAdjustmentRequest::class)->handle($request)))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and(refusedWith(fn () => app(RejectAdjustmentRequest::class)->handle($request, 'No')))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and(FeeChargeAdjustment::query()->count())->toBe(0)
        ->and($request->refresh()->status)->toBe(AdjustmentRequestStatus::Submitted);
});

it('refuses a second open request on a charge', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'march' => $march] = woSchool();
    $request = woRequest($march, 4_000);

    // A second write-off, or a cancellation, waits for the first to be decided.
    expect(refusedWith(fn () => woRequest($march, 1_000)))->toBe('charge|fees.adjustment.open_request')
        ->and(refusedWith(fn () => app(CancelCharge::class)->handle($march, null, null, 'Charged in error')))->toBe('charge|fees.adjustment.open_request');

    // The index holds it too, for two at the same moment.
    expectViolation(fn () => FeeAdjustmentRequest::factory()->writeOff()->create(['fee_charge_id' => $march->id]), 'fee_adjustment_requests_one_open');

    // Rejected (with a reason), the charge may be asked about again.
    ActsInSchool::signedIn($school, $principal);
    expect(refusedWith(fn () => app(RejectAdjustmentRequest::class)->handle($request, ' ')))->toBe('reason|fees.adjustment.decision_reason_required');
    app(RejectAdjustmentRequest::class)->handle($request, 'Ask the family first');
    ActsInSchool::signedIn($school, $accountant);
    expect($request->refresh()->status)->toBe(AdjustmentRequestStatus::Rejected)
        ->and($request->decision_reason)->toBe('Ask the family first')
        ->and(AuditEvent::query()->where('action', RejectAdjustmentRequest::WRITEOFF_AUDIT)->sole()->reason)->toBe('Ask the family first')
        ->and(woRequest($march, 1_000)->status)->toBe(AdjustmentRequestStatus::Submitted)
        ->and(FeeChargeAdjustment::query()->count())->toBe(0);
});

it('approving a request twice applies it once', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'march' => $march] = woSchool();
    $request = woRequest($march, 4_000);

    FeeCancellations::approve($school, $request, $principal, $accountant);
    $journals = DB::table('journals')->count();

    // A second click finds it decided: nothing more is written or posted, and it cannot be rejected after.
    ActsInSchool::signedIn($school, $principal);
    expect(refusedWith(fn () => app(ApproveAdjustmentRequest::class)->handle($request)))->toBe('decision|fees.adjustment.not_submitted')
        ->and(refusedWith(fn () => app(RejectAdjustmentRequest::class)->handle($request, 'No')))->toBe('decision|fees.adjustment.not_submitted')
        ->and(FeeChargeAdjustment::query()->count())->toBe(1)
        ->and(DB::table('journals')->count())->toBe($journals);

    // The database applies a request once: a second adjustment naming it is refused.
    expectViolation(fn () => FeeChargeAdjustment::factory()->create(['fee_charge_id' => $march->id, 'kind' => AdjustmentKind::WriteOff, 'amount' => Money::ngultrum(4_000), 'fee_adjustment_request_id' => $request->id]), 'fee_charge_adjustments_request_once');
    // And an adjustment names only a request of its own charge, kind and amount (the factory's charge posts nothing).
    ChecksBooksAfterEach::leaveUnchecked('a factory request on a factory charge, which has no journal');
    $elsewhere = FeeAdjustmentRequest::factory()->writeOff()->create(['amount' => Money::ngultrum(4_000)]);
    expectViolation(fn () => FeeChargeAdjustment::factory()->create(['fee_charge_id' => $march->id, 'kind' => AdjustmentKind::WriteOff, 'amount' => Money::ngultrum(4_000), 'fee_adjustment_request_id' => $elsewhere->id]), 'fee_charge_adjustments_request_foreign');
});

it('a decided request cannot be changed', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'march' => $march] = woSchool();
    $request = woRequest($march, 4_000);
    FeeCancellations::approve($school, $request, $principal, $accountant);

    // As sms_app: what was decided (the amount) by the decision's trigger, anything else by the freeze.
    expectViolation(fn () => DB::table('fee_adjustment_requests')->where('id', $request->id)->update(['amount' => 100]), 'fee_adjustment_requests_decided');
    expectViolation(fn () => DB::table('fee_adjustment_requests')->where('id', $request->id)->update(['reason' => 'Changed']), 'fee_adjustment_requests_freeze');

    // One still waiting keeps its columns free for the Actions (the factory's charge posts nothing).
    ChecksBooksAfterEach::leaveUnchecked('a factory request on a factory charge, which has no journal');
    $waiting = FeeAdjustmentRequest::factory()->create();
    expect(DB::table('fee_adjustment_requests')->where('id', $waiting->id)->update(['reason' => 'Typed again']))->toBe(1);
});

it('refuses to approve a write-off for more than is still owed', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema, 'march' => $march] = woSchool();
    expect(refusedWith(fn () => woRequest($march, 14_001)))->toBe('amount|fees.writeoff.more_than_owed')
        ->and(refusedWith(fn () => woRequest($march, 0)))->toBe('amount|fees.writeoff.amount_positive')
        ->and(refusedWith(fn () => woRequest($march, reason: ' ')))->toBe('reason|fees.writeoff.reason_required');
    $request = woRequest($march);

    // A payment arrives after the request: only Nu. 9,000 is still owed, so the Nu. 14,000 asked for is stale.
    FeePayments::record([[$pema->student_id, 5_000]]);
    ActsInSchool::signedIn($school, $principal);
    expect(refusedWith(fn () => app(ApproveAdjustmentRequest::class)->handle($request)))->toBe('decision|fees.adjustment.stale')
        ->and($request->refresh()->status)->toBe(AdjustmentRequestStatus::Submitted)
        ->and(FeeChargeAdjustment::query()->count())->toBe(0);
});

it('a resent write-off request is the one saved under the form\'s id', function (): void {
    ['march' => $march] = woSchool();
    $id = (string) Str::uuid7();
    $first = woRequest($march, 4_000, id: $id);

    expect(woRequest($march, 4_000, id: $id)->is($first))->toBeTrue()
        ->and($first->id)->toBe($id)
        ->and(FeeAdjustmentRequest::query()->count())->toBe(1)
        ->and(refusedWith(fn () => woRequest($march, 5_000, id: $id)))->toBe('form|fees.writeoff.changed')
        ->and(refusedWith(fn () => woRequest($march, id: 'nope')))->toBe('form|fees.writeoff.id_invalid');
});

it('the write-off step checks its own permission and writes only an approved request (C10a N1)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'march' => $march] = woSchool();
    $request = woRequest($march, 4_000);

    // WriteOffCharge::apply() is public and needs only a transaction: the accountant, who holds no
    // fees.writeoff.approve, cannot write off through it, and nobody can write off a request still waiting.
    expect(fn () => DB::transaction(fn () => app(WriteOffCharge::class)->apply($request, $accountant->id)))->toThrow(AuthorizationException::class);
    ActsInSchool::signedIn($school, $principal = FeeConcessions::userWith($school, Role::Principal));
    expect(refusedWith(fn () => DB::transaction(fn () => app(WriteOffCharge::class)->apply($request, $principal->id))))->toBe('decision|fees.adjustment.not_approved')
        ->and(FeeChargeAdjustment::query()->count())->toBe(0);
});
