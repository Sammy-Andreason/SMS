<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\AddAdHocCharge;
use App\Modules\Fees\Actions\ApproveAdjustmentRequest;
use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Actions\RejectAdjustmentRequest;
use App\Modules\Fees\Actions\RequestWriteOff;
use App\Modules\Fees\Actions\ReverseAdjustment;
use App\Modules\Fees\Actions\SetFeePlan;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\Calculation\CancellationPlan;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Queries\ChargeFactsReader;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeePayments;
use Tests\Support\LedgerChart;
use Tests\Support\LockOrder;
use Tests\Support\Money\ChecksBooksAfterEach;

/*
 * Cancelling a charge (design 3.6, 4.4, 6.3; D22): a credit note in effect. At once while nothing is paid on it in
 * its issue month; otherwise a request the principal approves. Cancelling releases what was paid to advance, reverses
 * a concession first, cancels the gross (P4) and, for a part, writes the concession again for what is kept. The
 * charge and its months stay, so generation never issues them again.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

function ccCancel(FeeCharge $charge, ?int $ngultrum = null, ?string $fromMonth = null, string $reason = 'Charged in error', ?string $id = null): FeeAdjustmentRequest|FeeChargeAdjustment
{
    return app(CancelCharge::class)->handle($charge, $ngultrum === null ? null : Money::ngultrum($ngultrum), $fromMonth === null ? null : CarbonImmutable::parse($fromMonth), $reason, $id);
}

/** ccCancel() that must write a request for the principal. */
function ccRequest(FeeCharge $charge, ?int $ngultrum = null, ?string $fromMonth = null, string $reason = 'Charged in error', ?string $id = null): FeeAdjustmentRequest
{
    $done = ccCancel($charge, $ngultrum, $fromMonth, $reason, $id);

    return $done instanceof FeeAdjustmentRequest ? $done : throw new LogicException('Cancelled at once, not asked for.');
}

/** ccCancel() that must cancel at once. */
function ccAtOnce(FeeCharge $charge, ?int $ngultrum = null, ?string $fromMonth = null, string $reason = 'Charged in error', ?string $id = null): FeeChargeAdjustment
{
    $done = ccCancel($charge, $ngultrum, $fromMonth, $reason, $id);

    return $done instanceof FeeChargeAdjustment ? $done : throw new LogicException('Asked for, not cancelled at once.');
}

it('cancelling a paid charge releases the money to advance', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-03-01');
    $march = FeeCharge::query()->sole();
    FeePayments::record([[$pema->student_id, 14_000]]);

    // Paid, and issued in March: the principal decides.
    $request = ccRequest($march, reason: 'Pema had left in February');
    expect([$request->kind, $request->amount->format(), $request->months_from, $request->status, $request->submitted_by_user_id])
        ->toBe([AdjustmentKind::Cancellation, 'Nu. 14,000.00', null, AdjustmentRequestStatus::Submitted, $accountant->id])
        ->and(FeeChargeAdjustment::query()->count())->toBe(0);

    FeeCancellations::approve($school, $request, $principal, $accountant);

    // The allocation went back to advance (P9), then the gross was cancelled (P4), today, by the principal.
    $balances = app(PartyBalances::class);
    $release = FeeAllocation::query()->whereNotNull('releases_allocation_id')->sole();
    $cancellation = FeeChargeAdjustment::query()->sole();
    expect([$cancellation->kind, $cancellation->amount->format(), $cancellation->effective_on->toDateString(), $cancellation->by_user_id, $cancellation->fee_adjustment_request_id, $cancellation->reason])
        ->toBe([AdjustmentKind::Cancellation, 'Nu. 14,000.00', '2026-11-15', $principal->id, $request->id, 'Pema had left in February'])
        ->and($release->allocated_on->toDateString())->toBe('2026-11-15')
        ->and(Outstanding::of([$march])[$march->id]->format())->toBe('Nu. 0.00')
        ->and(Outstanding::advancePerStudent()[$pema->student_id]->format())->toBe('Nu. 14,000.00')
        ->and($balances->balance('fees.receivable', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 0.00')
        ->and($balances->balance('fees.advance', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 14,000.00')
        ->and(FeeCancellations::net(FeeDues::head('TUI')->income_account_id))->toBe('Nu. 0.00')
        ->and(app(SourceJournals::class)->journal('fees.adjustment', $cancellation->id, 'applied')?->entryDate->toDateString())->toBe('2026-11-15')
        ->and(app(SourceJournals::class)->journal('fees.allocation', $release->id, 'released'))->not->toBeNull()
        ->and($request->refresh()->status)->toBe(AdjustmentRequestStatus::Approved);

    $event = AuditEvent::query()->where('action', CancelCharge::AUDIT)->sole();
    expect([$event->subject_id, $event->reason])->toBe([$march->id, 'Pema had left in February'])
        ->and($event->after)->toMatchArray(['amount' => 1_400_000, 'released' => 1, 'reversed' => 0, 'conceded' => 0, 'request_id' => $request->id])
        ->and(AuditEvent::query()->where('action', 'fees.adjustment_request.approved')->count())->toBe(1);
});

it('cancelling a charge with a concession reverses the concession first', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeConcessions::approve($school, FeeConcessions::propose($pema, '0.2'), $principal, $accountant);
    FeeDues::generate($pema, '2026-03-01');
    $november = FeeCancellations::chargeFor($pema, '2026-03-01');
    $tui = FeeDues::head('TUI');
    $concession = FeeChargeAdjustment::query()->where('fee_charge_id', $november->id)->sole();

    // Design 4.4's example at Nu. 14,000 and 20%: after P1 and P3, income 14,000, concessions 2,800, receivable 11,200.
    $receivable = fn (): string => FeeCancellations::net(LedgerChart::account('1200')->id, $pema->student_id);
    $before = [FeeCancellations::net($tui->income_account_id), FeeCancellations::net($tui->concession_account_id), $receivable()];

    // Issued in March: the principal decides.
    FeeCancellations::approve($school, ccRequest($november), $principal, $accountant);

    // The concession reversed first (reverse of P3: concessions back to 0, receivable 14,000), then the gross (P4).
    $rows = FeeChargeAdjustment::query()->where('fee_charge_id', $november->id)->orderBy('id')->get();
    // (Made in one millisecond, so read without order; the database's check refuses the cancellation before the reversal.)
    expect($rows->map(fn (FeeChargeAdjustment $row): array => [$row->kind->value, $row->amount->format(), $row->reverses_adjustment_id, $row->fee_concession_id])->all())->toEqualCanonicalizing([
        ['concession', 'Nu. 2,800.00', null, $concession->fee_concession_id],
        ['concession', 'Nu. 2,800.00', $concession->id, $concession->fee_concession_id],
        ['cancellation', 'Nu. 14,000.00', null, null],
    ])
        ->and(app(SourceJournals::class)->journal('fees.adjustment', $concession->id, ReverseAdjustment::EVENT)?->entryDate->toDateString())->toBe('2026-11-15')
        ->and($before)->toBe(['Nu. 14,000.00', '-Nu. 2,800.00', '-Nu. 11,200.00'])
        // Income 0, concessions 0, receivable 0 (receivable is a debit balance: its net credit reads 0 too).
        ->and([FeeCancellations::net($tui->income_account_id), FeeCancellations::net($tui->concession_account_id), $receivable()])
        ->toBe(['Nu. 0.00', 'Nu. 0.00', 'Nu. 0.00'])
        ->and(Outstanding::of([$november])[$november->id]->format())->toBe('Nu. 0.00');
});

it('a part cancellation keeps a concession on the months kept', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeConcessions::approve($school, FeeConcessions::propose($pema, '0.25'), $principal, $accountant);
    // Half-yearly from March, set in October: setting the plan charges the half-years at once (SetFeePlan's own run).
    Carbon::setTestNow('2026-10-20 10:00:00');
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    Carbon::setTestNow('2026-11-15 10:00:00');
    $half = FeeCancellations::chargeFor($pema, '2026-03-01');
    expect([$half->months, $half->amount->format()])->toBe([6, 'Nu. 84,000.00']);
    // Paid in full (Nu. 63,000 after the concession), in one payment.
    FeePayments::record([[$pema->student_id, 63_000]]);
    expect(Outstanding::of([$half])[$half->id]->format())->toBe('Nu. 0.00');

    // Pema leaves at the end of June (D22): July and August are cancelled. Paid, so the principal decides.
    $request = ccRequest($half, fromMonth: '2026-07-01', reason: 'Left in June');
    expect([$request->amount->format(), $request->months_from?->toDateString()])->toBe(['Nu. 28,000.00', '2026-07-01']);
    FeeCancellations::approve($school, $request, $principal, $accountant);

    // Reversed Nu. 21,000; cancelled Nu. 28,000; written again 25% of the Nu. 56,000 kept: Nu. 14,000. The payment
    // was released whole, and the Nu. 42,000 the months kept owe put back on them (P8): they owe nothing, and fees
    // paid are not refunded (D22): Nu. 21,000 is advance.
    $rows = FeeChargeAdjustment::query()->where('fee_charge_id', $half->id)->orderBy('id')->get();
    expect($rows->map(fn (FeeChargeAdjustment $row): array => [$row->kind->value, $row->amount->format(), $row->reverses_adjustment_id !== null])->all())->toEqualCanonicalizing([
        ['concession', 'Nu. 21,000.00', false],
        ['concession', 'Nu. 21,000.00', true],
        ['cancellation', 'Nu. 28,000.00', false],
        ['concession', 'Nu. 14,000.00', false],
    ])
        ->and(Outstanding::of([$half])[$half->id]->format())->toBe('Nu. 0.00')
        ->and(Outstanding::advancePerStudent()[$pema->student_id]->format())->toBe('Nu. 21,000.00')
        ->and(app(PartyBalances::class)->balance('fees.advance', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 21,000.00')
        ->and(FeeAllocation::query()->where('fee_charge_id', $half->id)->where('at_receipt', false)->whereNull('releases_allocation_id')->sole()->amount->format())->toBe('Nu. 42,000.00')
        // With September's half-year untouched (Nu. 84,000 less its Nu. 21,000): receivable Nu. 63,000, income
        // Nu. 140,000, concessions Nu. 35,000.
        ->and(app(PartyBalances::class)->balance('fees.receivable', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 63,000.00')
        ->and(FeeCancellations::net(FeeDues::head('TUI')->income_account_id))->toBe('Nu. 140,000.00')
        ->and(FeeCancellations::net(FeeDues::head('TUI')->concession_account_id))->toBe('-Nu. 35,000.00');

    $written = $rows->first(fn (FeeChargeAdjustment $row): bool => $row->kind === AdjustmentKind::Concession && $row->amount->equals(Money::ngultrum(14_000))) ?? throw new LogicException('no concession written again');
    expect(app(SourceJournals::class)->journal('fees.adjustment', $written->id, 'applied')?->entryDate->toDateString())->toBe('2026-11-15');

    // The reversal is posted before the cancellation (design 4.4), by journal number (review M1): the database's check
    // alone would not refuse the other order here (Nu. 21,000 + 28,000 is within Nu. 84,000).
    $original = $rows->first(fn (FeeChargeAdjustment $row): bool => $row->kind === AdjustmentKind::Concession && $row->reverses_adjustment_id === null && $row->amount->equals(Money::ngultrum(21_000))) ?? throw new LogicException('no concession');
    $cancellation = $rows->first(fn (FeeChargeAdjustment $row): bool => $row->kind === AdjustmentKind::Cancellation) ?? throw new LogicException('no cancellation');
    $number = function (?JournalRef $journal): string {
        $no = DB::table('journals')->where('id', $journal?->id)->value('journal_no');

        return is_string($no) ? $no : '';
    };
    expect($number(app(SourceJournals::class)->journal('fees.adjustment', $original->id, 'reversed')) < $number(app(SourceJournals::class)->journal('fees.adjustment', $cancellation->id, 'applied')))->toBeTrue()
        ->and($number(app(SourceJournals::class)->journal('fees.adjustment', $cancellation->id, 'applied')) < $number(app(SourceJournals::class)->journal('fees.adjustment', $written->id, 'applied')))->toBeTrue();
});

it('refuses to cancel by month a charge already part cancelled, then and at approval', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    Carbon::setTestNow('2026-10-20 10:00:00');
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    Carbon::setTestNow('2026-11-15 10:00:00');
    $half = FeeCancellations::chargeFor($pema, '2026-03-01');

    // A by-month request waits; meanwhile Nu. 1,000 of the charge is cancelled by amount (another request, rejected
    // first so it may be asked). Approving the by-month one now would price months the charge no longer has whole.
    $byMonth = ccRequest($half, fromMonth: '2026-07-01', reason: 'Left in June');
    ActsInSchool::signedIn($school, $principal);
    app(RejectAdjustmentRequest::class)->handle($byMonth, 'Ask again later');
    ActsInSchool::signedIn($school, $accountant);
    FeeCancellations::approve($school, ccRequest($half, 1_000, reason: 'Overcharged'), $principal, $accountant);

    // Part cancelled: by month is refused (review C1); an amount still may be asked for.
    expect(refusedWith(fn () => ccCancel($half, fromMonth: '2026-07-01', reason: 'Left in June')))->toBe('from_month|fees.cancel.already_part_cancelled')
        ->and(ccRequest($half, 2_000, reason: 'Overcharged again'))->toBeInstanceOf(FeeAdjustmentRequest::class);

    // A by-month request made before a cancellation came in is stale at approval: insert one as it would stand.
    $other = FeeCancellations::chargeFor($pema, '2026-09-01');
    $waiting = ccRequest($other, fromMonth: '2027-01-01', reason: 'Leaving in December');
    ChecksBooksAfterEach::leaveUnchecked('a cancellation written by hand beside a waiting request, to make it stale');
    FeeChargeAdjustment::factory()->create(['fee_charge_id' => $other->id, 'kind' => AdjustmentKind::Cancellation, 'amount' => Money::ngultrum(1_000)]);
    ActsInSchool::signedIn($school, $principal);
    expect(refusedWith(fn () => app(ApproveAdjustmentRequest::class)->handle($waiting)))->toBe('decision|fees.adjustment.stale');
});

it('cancels an unpaid charge in its issue month at once, and asks for approval otherwise', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    FeeCancellations::generateOn($pema, '2026-03-01');
    $march = FeeCharge::query()->sole();

    // Issued in October, today November: a request, nothing written to the charge, nothing posted.
    expect(ccCancel($march, 5_000))->toBeInstanceOf(FeeAdjustmentRequest::class)
        ->and(FeeChargeAdjustment::query()->count())->toBe(0)
        ->and(Outstanding::of([$march])[$march->id]->format())->toBe('Nu. 14,000.00');

    // Issued today and unpaid: at once, Nu. 5,000 of it, posted (P4) and audited.
    FeeDues::generate($pema, '2026-11-15');
    $november = FeeCancellations::chargeFor($pema, '2026-11-01');
    $cancellation = ccAtOnce($november, 5_000);
    expect([$cancellation->amount->format(), $cancellation->fee_adjustment_request_id])->toBe(['Nu. 5,000.00', null])
        ->and(Outstanding::of([$november])[$november->id]->format())->toBe('Nu. 9,000.00')
        ->and(app(SourceJournals::class)->journal('fees.adjustment', $cancellation->id, 'applied'))->not->toBeNull()
        ->and(AuditEvent::query()->where('action', CancelCharge::AUDIT)->where('subject_id', $november->id)->count())->toBe(1);

    // Paid in part, even in its issue month: the principal decides.
    // Nu. 15,000 settles March, the oldest (D15), and Nu. 1,000 of April, issued today.
    $april = FeeCancellations::chargeFor($pema, '2026-04-01');
    app(RecordPayment::class)->handle(FeePayments::input([[$pema->student_id, 15_000]], on: '2026-11-15', ref: 'MB-2001'));
    expect(Outstanding::of([$april])[$april->id]->format())->toBe('Nu. 13,000.00')
        ->and(ccCancel($april, 1_000))->toBeInstanceOf(FeeAdjustmentRequest::class)
        ->and(ccCancel(FeeCancellations::chargeFor($pema, '2026-10-01')))->toBeInstanceOf(FeeChargeAdjustment::class);
});

it('cancelled months are never generated again', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-15');
    $november = FeeCancellations::chargeFor($pema, '2026-11-01');
    ccCancel($november);
    $count = FeeCharge::query()->count();

    // The charge row and its months stay: a later run adds nothing for November.
    FeeDues::generate($pema, '2026-11-15');
    expect(FeeCharge::query()->count())->toBe($count)
        ->and(FeeCharge::query()->whereKey($november->id)->exists())->toBeTrue()
        ->and(FeeDues::rows($pema))->toContain(['TUI', '2026-11-01..2026-11-30', 1, 'Nu. 14,000.00', '2026-11-15', '2026-11-25']);
});

it('refuses what it cannot cancel', function (): void {
    ['school' => $school, 'pema' => $pema] = FeeCancellations::school();
    FeeCancellations::generateOn($pema, '2026-03-01');
    FeeDues::generate($pema, '2026-11-15');
    $november = FeeCancellations::chargeFor($pema, '2026-11-01');
    $refusal = fn (Closure $cancel): ?string => refusedWith($cancel);

    expect($refusal(fn () => ccCancel($november, reason: '  ')))->toBe('reason|fees.cancel.reason_required')
        ->and($refusal(fn () => ccCancel($november, 100, '2026-11-01')))->toBe('amount|fees.cancel.amount_or_month')
        ->and($refusal(fn () => app(CancelCharge::class)->handle($november, Money::zero(), null, 'x')))->toBe('amount|fees.cancel.amount_positive')
        ->and($refusal(fn () => ccCancel($november, 14_001)))->toBe('amount|fees.cancel.more_than_open')
        ->and($refusal(fn () => ccCancel($november, fromMonth: '2026-12-01')))->toBe('from_month|fees.cancel.month_outside')
        ->and($refusal(fn () => ccCancel($november, fromMonth: '2026-10-01')))->toBe('from_month|fees.cancel.month_outside')
        ->and($refusal(fn () => ccCancel($november, id: 'not-a-uuid')))->toBe('form|fees.cancel.id_invalid');

    // A charge with no months has none to cancel from.
    $adHoc = app(AddAdHocCharge::class)->handle($pema->student_id, $pema->id, FeeDues::head('MIS')->id, Money::ngultrum(500), CarbonImmutable::parse('2026-11-30'), 'Lost library book');
    expect($refusal(fn () => ccCancel($adHoc, fromMonth: '2026-11-01')))->toBe('from_month|fees.cancel.no_months');

    // Cancelled whole: nothing is left.
    ccCancel($november);
    expect($refusal(fn () => ccCancel($november)))->toBe('charge|fees.cancel.nothing_open');

    // A request waiting: refused, until it is decided.
    $march = FeeCancellations::chargeFor($pema, '2026-03-01');
    ccCancel($march, 100);
    expect($refusal(fn () => ccCancel($march, 200)))->toBe('charge|fees.adjustment.open_request');

    // Only fees.charge.adjust: the principal, support and a facilitator cannot.
    foreach ([Role::Principal, Role::Facilitator] as $role) {
        ActsInSchool::none();
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(fn () => ccCancel($november))->toThrow(AuthorizationException::class);
    }
    ActsInSchool::none();
    ActsInSchool::asSupport($school);
    expect(fn () => ccCancel($november))->toThrow(AuthorizationException::class);
});

it('a resent cancellation is the one saved under the form\'s id', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    FeeCancellations::generateOn($pema, '2026-03-01');
    FeeDues::generate($pema, '2026-11-15');
    $november = FeeCancellations::chargeFor($pema, '2026-11-01');
    $march = FeeCancellations::chargeFor($pema, '2026-03-01');
    $id = (string) Str::uuid7();
    $requestId = (string) Str::uuid7();

    $first = ccCancel($november, 1_000, id: $id);
    $request = ccCancel($march, 1_000, id: $requestId);
    $journals = DB::table('journals')->count();

    // The same form again: the same adjustment, the same request, nothing more posted.
    expect(ccCancel($november, 1_000, id: $id)->is($first))->toBeTrue()
        ->and(ccCancel($march, 1_000, id: $requestId)->is($request))->toBeTrue()
        ->and([$first->id, $request->id])->toBe([$id, $requestId])
        ->and(FeeChargeAdjustment::query()->count())->toBe(1)
        ->and(FeeAdjustmentRequest::query()->count())->toBe(1)
        ->and(DB::table('journals')->count())->toBe($journals)
        // Another submission under the same id is refused.
        ->and(refusedWith(fn () => ccCancel($november, 2_000, id: $id)))->toBe('form|fees.cancel.changed')
        ->and(refusedWith(fn () => ccCancel($march, 1_000, reason: 'Other', id: $requestId)))->toBe('form|fees.cancel.changed');
});

it('takes its locks in the plan\'s order', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeConcessions::approve($school, FeeConcessions::propose($pema, '0.2'), $principal, $accountant);
    FeeDues::generate($pema, '2026-03-01');
    FeePayments::record([[$pema->student_id, 5_000]]);
    $request = ccRequest(FeeCharge::query()->sole());

    ActsInSchool::signedIn($school, $principal);
    $locks = LockOrder::record(fn () => app(ApproveAdjustmentRequest::class)->handle($request));

    // Design 5.5: the student, every fee enrolment, the request, the payment released (step 6), the month (step 7).
    expect(array_slice($locks, 0, 5))->toBe(['students key share', 'fee_enrolments update', 'fee_adjustment_requests update', 'fee_payments update', 'fiscal_periods share']);
});

it('cancelling a written-off charge keeps the write-off and releases what was paid', function (): void {
    // Review M6, an accountant's question (should a cancellation reverse a write-off first?): pinned as built, so a
    // change is deliberate. Nu. 4,000 written off, Nu. 10,000 paid, then cancelled whole.
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeCancellations::generateOn($pema, '2026-03-01');
    $march = FeeCharge::query()->sole();
    FeeCancellations::approve($school, app(RequestWriteOff::class)->handle($march, Money::ngultrum(4_000), 'Hardship'), $principal, $accountant);
    FeePayments::record([[$pema->student_id, 10_000]]);
    FeeCancellations::approve($school, ccRequest($march), $principal, $accountant);

    expect(FeeChargeAdjustment::query()->where('kind', AdjustmentKind::Cancellation)->sole()->amount->format())->toBe('Nu. 10,000.00')
        ->and(FeeCancellations::net(LedgerChart::account('5500')->id))->toBe('-Nu. 4,000.00')
        ->and(Outstanding::of([$march])[$march->id]->format())->toBe('Nu. 0.00')
        ->and(Outstanding::advancePerStudent()[$pema->student_id]->format())->toBe('Nu. 10,000.00');
});

it('a resent at-once cancellation by month is the same only from the same month', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    // Half-yearly set today: the half-years are issued today, so a cancellation of one is made at once.
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    $half = FeeCancellations::chargeFor($pema, '2026-03-01');
    $id = (string) Str::uuid7();

    $first = ccAtOnce($half, fromMonth: '2026-07-01', id: $id);
    // Review M4: the row holds no month, so the month sent is matched against the one the cancellation recorded.
    expect(ccCancel($half, fromMonth: '2026-07-01', id: $id)->is($first))->toBeTrue()
        ->and(refusedWith(fn () => ccCancel($half, fromMonth: '2026-08-01', id: $id)))->toBe('form|fees.cancel.changed')
        ->and(refusedWith(fn () => ccCancel($half, id: $id)))->toBe('form|fees.cancel.changed');
});

it('refuses a form id another school\'s request or adjustment holds, after the rollback', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    FeeCancellations::generateOn($pema, '2026-03-01');
    FeeDues::generate($pema, '2026-11-15');
    $march = FeeCancellations::chargeFor($pema, '2026-03-01');
    $november = FeeCancellations::chargeFor($pema, '2026-11-01');
    [, $b] = twoSchools();
    ChecksBooksAfterEach::leaveUnchecked('another school\'s factory request and adjustment, on factory charges with no journal');
    [$request, $adjustment] = inSchool($b, fn (): array => [FeeAdjustmentRequest::factory()->create(), FeeChargeAdjustment::factory()->create()]);

    // Review M8: the insert meets the other school's key, rolls back, and FormId::answer() finds nothing it may see.
    expect(refusedWith(fn () => ccCancel($march, id: $request->id)))->toBe('form|fees.cancel.id_invalid')
        ->and(refusedWith(fn () => ccCancel($november, id: $adjustment->id)))->toBe('form|fees.cancel.id_invalid')
        ->and(refusedWith(fn () => app(RequestWriteOff::class)->handle($march, Money::ngultrum(100), 'Hardship', $request->id)))->toBe('form|fees.writeoff.id_invalid')
        ->and(FeeAdjustmentRequest::query()->count() + FeeChargeAdjustment::query()->count())->toBe(0);
});

it('checks its own permission where it writes an adjustment for a caller', function (): void {
    // Review M2: CancelCharge::apply() and ReverseAdjustment write money for whoever calls them; each asks for
    // fees.charge.adjust or fees.cancellation.approve itself, as ReleaseAllocation does.
    ['school' => $school, 'pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-15');
    $november = FeeCancellations::chargeFor($pema, '2026-11-01');
    ActsInSchool::none();
    $facilitator = ActsInSchool::userWithRole($school, Role::Facilitator);
    ActsInSchool::signedIn($school, $facilitator);

    expect(fn () => DB::transaction(fn () => app(CancelCharge::class)->apply($november, CancellationPlan::for(ChargeFactsReader::facts($november), null, null), 'x', $facilitator->id)))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => DB::transaction(fn () => app(ReverseAdjustment::class)->handle(FeeChargeAdjustment::factory()->make(), CarbonImmutable::parse('2026-11-15'), 'x', $facilitator->id)))
        ->toThrow(AuthorizationException::class)
        ->and(FeeChargeAdjustment::query()->count())->toBe(0);
});
