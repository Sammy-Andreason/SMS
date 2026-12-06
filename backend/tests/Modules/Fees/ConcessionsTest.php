<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ApproveConcession;
use App\Modules\Fees\Actions\EndConcession;
use App\Modules\Fees\Actions\RejectConcession;
use App\Modules\Fees\Actions\SetFeePlan;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\ConcessionStatus;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Jobs\GenerateDuesJob;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Posting\ConcessionApplied;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\People\Models\Enrolment;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\LedgerChart;
use Tests\Support\Money\ChecksBooksAfterEach;

/*
 * Concessions (design 3.5, 3.6, 6.3; D11, D12, D13, D34): proposed by the accountant, approved by the principal and
 * never by the maker, and written as adjustments with each new charge of their head, posted as P3.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * FeeDues::school() with Pema enrolled from March and a principal.
 *
 * @param  array<string, int>  $prices
 * @return array{school: School, accountant: User, principal: User, pema: Enrolment}
 */
function concessionSchool(array $prices = []): array
{
    ['school' => $school, 'accountant' => $accountant, 'section' => $section] = FeeDues::school(prices: $prices);
    $pema = FeeEnrolments::enrol($section, 'Pema');
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);

    return ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema];
}

it('a percent concession reduces each new charge', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = concessionSchool();
    $concession = FeeConcessions::approve($school, FeeConcessions::propose($pema, '0.25', from: '2026-04-01'), $principal, $accountant);

    FeeDues::generate($pema, '2026-05-05');

    // March's charge comes before the concession's months; April's and May's carry Nu. 3,500 each, gross Nu. 14,000.
    expect(FeeConcessions::rows($pema))->toBe([
        ['2026-03-01..2026-03-31', 'Nu. 14,000.00', []],
        ['2026-04-01..2026-04-30', 'Nu. 14,000.00', ['Nu. 3,500.00']],
        ['2026-05-01..2026-05-31', 'Nu. 14,000.00', ['Nu. 3,500.00']],
    ]);

    // Each adjustment: a concession, effective the day its charge was made, by the principal who approved it, with the
    // concession's reason, and its P3 journal; what is owed is net, and the books say so.
    $adjustments = FeeChargeAdjustment::query()->orderBy('id')->get();
    expect($adjustments->map(fn (FeeChargeAdjustment $a): array => [$a->kind, $a->effective_on->toDateString(), $a->by_user_id, $a->reason, $a->fee_concession_id])->unique(fn (array $row): string => json_encode($row) ?: '')->values()->all())
        ->toEqual([[AdjustmentKind::Concession, '2026-05-05', $principal->id, 'Merit scholarship', $concession->id]])
        ->and(DB::table('journals')->where('source_type', ConcessionApplied::SOURCE_TYPE)->where('source_event', ConcessionApplied::EVENT)->orderBy('source_id')->pluck('source_id')->all())
        ->toBe($adjustments->pluck('id')->sort()->values()->all())
        ->and(Outstanding::perStudent())->toEqual([$pema->student_id => Money::ngultrum(35_000)])
        ->and(app(PartyBalances::class)->balance('fees.receivable', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 35,000.00');

    // P3 from the books: the head's concession account debited, Fees receivable credited for the student, on the day.
    $journal = app(SourceJournals::class)->journal(ConcessionApplied::SOURCE_TYPE, $adjustments[0]->id ?? '', ConcessionApplied::EVENT);
    expect($journal?->entryDate->toDateString())->toBe('2026-05-05')
        ->and(JournalLine::query()->where('journal_id', $journal?->id)->orderBy('line_no')->get()
            ->map(fn (JournalLine $line): array => [$line->account_id, $line->debit_amount->chhetrum, $line->credit_amount->chhetrum, $line->party_id])->all())
        ->toBe([
            [FeeDues::head('TUI')->concession_account_id, 350_000, 0, null],
            [LedgerChart::account('1200')->id, 0, 350_000, $pema->student_id],
        ]);

    // Run again: nothing new, no adjustment twice.
    FeeDues::generate($pema, '2026-05-05');
    expect(FeeChargeAdjustment::query()->count())->toBe(2);
});

it('a concession does not change issued charges', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = concessionSchool();
    FeeDues::generate($pema, '2026-04-05');

    // Approved from March, after March's and April's charges were made: only May's carries it (D13).
    FeeConcessions::approve($school, FeeConcessions::propose($pema, '0.25'), $principal, $accountant);
    FeeDues::generate($pema, '2026-05-05');

    expect(FeeConcessions::rows($pema))->toBe([
        ['2026-03-01..2026-03-31', 'Nu. 14,000.00', []],
        ['2026-04-01..2026-04-30', 'Nu. 14,000.00', []],
        ['2026-05-01..2026-05-31', 'Nu. 14,000.00', ['Nu. 3,500.00']],
    ]);
});

it('an unapproved concession does nothing', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = concessionSchool();
    $waiting = FeeConcessions::propose($pema, '0.25');
    $rejected = FeeConcessions::propose($pema, '0.5', type: 'Hardship');
    ActsInSchool::signedIn($school, $principal);
    app(RejectConcession::class)->handle($rejected, 'Not eligible this year');
    ActsInSchool::signedIn($school, $accountant);

    FeeDues::generate($pema, '2026-05-05');

    expect(FeeChargeAdjustment::query()->count())->toBe(0)
        ->and($waiting->fresh()?->status)->toBe(ConcessionStatus::Submitted)
        ->and($rejected->fresh()?->only(['status', 'decision', 'decision_reason', 'decided_by_user_id']))->toEqual([
            'status' => ConcessionStatus::Rejected, 'decision' => ApprovalDecision::Rejected, 'decision_reason' => 'Not eligible this year', 'decided_by_user_id' => $principal->id,
        ])
        ->and(AuditEvent::query()->where('action', 'fees.concession.rejected')->sole()->reason)->toBe('Not eligible this year');

    // A rejected one is never approved after all, and one is decided once.
    ActsInSchool::signedIn($school, $principal);
    expect(refusedWith(fn () => app(ApproveConcession::class)->handle($rejected)))->toBe('decision|fees.concession.not_submitted');
    app(ApproveConcession::class)->handle($waiting);
    expect(refusedWith(fn () => app(ApproveConcession::class)->handle($waiting)))->toBe('decision|fees.concession.not_submitted');
    expect(refusedWith(fn () => app(RejectConcession::class)->handle($waiting, 'Changed my mind')))->toBe('decision|fees.concession.not_submitted');
    expect(AuditEvent::query()->where('action', 'fees.concession.approved')->count())->toBe(1);
});

it('the maker cannot approve', function (): void {
    ['school' => $school, 'pema' => $pema] = concessionSchool();
    // One person who is both accountant and principal proposes: they may not approve it (D34), another principal may.
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);
    ActsInSchool::signedIn($school, $both);
    $concession = FeeConcessions::propose($pema);

    expect(refusedWith(fn () => app(ApproveConcession::class)->handle($concession)))->toBe('decision|'.ApprovalRefused::MAKER);
    expect(refusedWith(fn () => app(RejectConcession::class)->handle($concession, 'My own proposal')))->toBe('decision|'.ApprovalRefused::MAKER);

    // The accountant may not decide at all; the other principal may.
    ActsInSchool::signedIn($school, FeeConcessions::userWith($school, Role::Accountant));
    expect(refusedWith(fn () => app(ApproveConcession::class)->handle($concession)))->toBe('decision|'.ApprovalRefused::PERMISSION);
    $other = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $other);
    expect(app(ApproveConcession::class)->handle($concession)->only(['status', 'decided_by_user_id']))->toEqual(['status' => ConcessionStatus::Approved, 'decided_by_user_id' => $other->id]);

    // A decided concession keeps its terms, as the database holds it.
    expect(fn () => DB::transaction(fn () => FeeConcession::query()->whereKey($concession->id)->update(['rate' => '0.5'])))->toThrow(QueryException::class, 'fee_concessions_decided');
});

it('a fixed concession per month is capped at the charge', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = concessionSchool();
    // Nu. 20,000 a month for March only, on Nu. 14,000 of tuition: the whole charge, so March is owed nothing.
    FeeConcessions::approve($school, FeeConcessions::propose($pema, fixedNgultrum: 20_000, to: '2026-03-01'), $principal, $accountant);
    // Nu. 2,000 a month from April, for a student on the half-yearly plan from April: April to August is five months.
    FeeConcessions::approve($school, FeeConcessions::propose($pema, fixedNgultrum: 2_000, from: '2026-04-01', type: 'Staff child'), $principal, $accountant);
    // Saving the plan generates as of today (November): every instalment so far.
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-04-01'));

    expect(FeeConcessions::rows($pema))->toBe([
        ['2026-03-01..2026-03-31', 'Nu. 14,000.00', ['Nu. 14,000.00']],
        ['2026-04-01..2026-08-31', 'Nu. 70,000.00', ['Nu. 10,000.00']],
        ['2026-09-01..2027-02-28', 'Nu. 84,000.00', ['Nu. 12,000.00']],
    ])
        ->and(Outstanding::perStudent())->toEqual([$pema->student_id => Money::ngultrum(132_000)]);

    // A head with no months takes no fixed concession.
    expect(refusedWith(fn () => FeeConcessions::propose($pema, fixedNgultrum: 2_000, head: 'DEV', type: 'Hardship')))->toBe('method|fees.concession.fixed_needs_plan_head');
});

it('an adjustment cannot take a charge below zero', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('adjustments are written straight to the table, with no journal');
    ['principal' => $principal, 'pema' => $pema] = concessionSchool();
    FeeDues::generate($pema, '2026-03-05');
    $charge = FeeCharge::query()->sole();
    $adjust = fn (int $ngultrum, ?string $reverses = null): Closure => fn () => DB::transaction(fn () => FeeChargeAdjustment::query()->create([
        'fee_charge_id' => $charge->id, 'kind' => AdjustmentKind::Cancellation, 'amount' => Money::ngultrum($ngultrum),
        'effective_on' => '2026-03-05', 'reason' => 'Charged in error', 'reverses_adjustment_id' => $reverses, 'by_user_id' => $principal->id,
    ]));

    // As sms_app: Nu. 10,000 then Nu. 4,000 is the whole charge; one chhetrum more is refused.
    $first = $adjust(10_000)();
    $adjust(4_000)();
    expect($adjust(1))->toThrow(QueryException::class, 'fee_charge_adjustments_not_over_settled');

    // Reversing the first frees its Nu. 10,000 (a reversal is not in force, nor is what it reverses); a second
    // reversal of it is refused.
    $adjust(10_000, $first->id)();
    $adjust(10_000)();
    expect(fn () => $adjust(10_000, $first->id)())->toThrow(QueryException::class, 'fee_charge_adjustments_school_id_reverses_adjustment_id_unique')
        ->and(Outstanding::of([$charge]))->toEqual([$charge->id => Money::zero()]);
});

it('cannot update or delete an adjustment', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = concessionSchool();
    FeeConcessions::approve($school, FeeConcessions::propose($pema), $principal, $accountant);
    FeeDues::generate($pema, '2026-03-05');
    $adjustment = FeeChargeAdjustment::query()->sole();

    foreach (['update fee_charge_adjustments set reason = \'Changed\'', 'delete from fee_charge_adjustments', 'truncate fee_charge_adjustments'] as $sql) {
        expect(fn () => DB::transaction(fn () => DB::statement($sql)))->toThrow(QueryException::class, 'permission denied');
    }
    expect(fn () => DB::transaction(fn () => $adjustment->forceFill(['reason' => 'Changed'])->save()))->toThrow(QueryException::class, 'permission denied');

    $owner = DB::connection('pgsql_owner');
    expect(fn () => $owner->transaction(fn () => $owner->statement('update fee_charge_adjustments set reason = \'Changed\'')))->toThrow(QueryException::class, 'fee_charge_adjustments_insert_only');
});

it('applies an approved concession from the nightly job, with nobody signed in', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = concessionSchool();
    FeeConcessions::approve($school, FeeConcessions::propose($pema), $principal, $accountant);
    ActsInSchool::none();
    ActsInSchool::as($school);

    Carbon::setTestNow('2026-03-04 20:00:00');
    GenerateDuesJob::dispatchSync();

    expect(FeeConcessions::rows($pema))->toBe([['2026-03-01..2026-03-31', 'Nu. 14,000.00', ['Nu. 3,500.00']]])
        ->and(FeeChargeAdjustment::query()->sole()->by_user_id)->toBe($principal->id)
        // The day's event counts the gross charged and what the concessions took off it.
        ->and(AuditEvent::query()->where('action', GenerateDuesJob::AUDIT)->sole()->after)->toMatchArray(['total' => 1_400_000, 'conceded' => 350_000]);
});

it('ends a concession from a month: later charges no longer carry it', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = concessionSchool();
    $concession = FeeConcessions::approve($school, FeeConcessions::propose($pema), $principal, $accountant);

    expect(refusedWith(fn () => app(EndConcession::class)->handle($concession, CarbonImmutable::parse('2026-02-01'), 'Left the hostel')))->toBe('to_month|fees.concession.end_out_of_range');
    expect(refusedWith(fn () => app(EndConcession::class)->handle($concession, CarbonImmutable::parse('2026-04-01'), ' ')))->toBe('reason|fees.concession.end_reason_required');
    app(EndConcession::class)->handle($concession, CarbonImmutable::parse('2026-04-01'), 'Scholarship withdrawn');
    // Ended, it ends no later.
    expect(refusedWith(fn () => app(EndConcession::class)->handle($concession, CarbonImmutable::parse('2026-05-01'), 'Again')))->toBe('to_month|fees.concession.not_approved');

    FeeDues::generate($pema, '2026-05-05');

    expect(FeeConcessions::rows($pema))->toBe([
        ['2026-03-01..2026-03-31', 'Nu. 14,000.00', ['Nu. 3,500.00']],
        ['2026-04-01..2026-04-30', 'Nu. 14,000.00', ['Nu. 3,500.00']],
        ['2026-05-01..2026-05-31', 'Nu. 14,000.00', []],
    ])
        ->and($concession->fresh()?->only(['status', 'to_month']))->toEqual(['status' => ConcessionStatus::Ended, 'to_month' => CarbonImmutable::parse('2026-04-01')])
        ->and(AuditEvent::query()->where('action', 'fees.concession.ended')->sole()->reason)->toBe('Scholarship withdrawn');
});

it('refuses what a concession cannot be', function (): void {
    ['pema' => $pema] = concessionSchool();
    expect(refusedWith(fn () => FeeConcessions::propose($pema, '0')))->toBe('rate|fees.concession.rate_invalid');
    expect(refusedWith(fn () => FeeConcessions::propose($pema, '1.5')))->toBe('rate|fees.concession.rate_invalid');
    expect(refusedWith(fn () => FeeConcessions::propose($pema, '0.1234567')))->toBe('rate|fees.concession.rate_invalid');
    expect(refusedWith(fn () => FeeConcessions::propose($pema, fixedNgultrum: 0)))->toBe('amount|fees.concession.amount_required');
    expect(refusedWith(fn () => FeeConcessions::propose($pema, from: '2026-03-02')))->toBe('from_month|fees.enrolment.not_first_of_month');
    expect(refusedWith(fn () => FeeConcessions::propose($pema, from: '2026-05-01', to: '2026-04-01')))->toBe('to_month|fees.enrolment.months_reversed');
    expect(refusedWith(fn () => FeeConcessions::propose($pema, from: '2027-03-01')))->toBe('from_month|fees.enrolment.month_not_billed');
    expect(refusedWith(fn () => FeeConcessions::propose($pema, head: 'ENR')))->toBe('fee_head_id|fees.concession.head_not_generated');

    // A whole scholarship is fine; the same type again over its months is refused, another type is not.
    FeeConcessions::propose($pema, '1', to: '2026-06-01');
    expect(refusedWith(fn () => FeeConcessions::propose($pema, '0.1', from: '2026-06-01')))->toBe('from_month|fees.concession.overlaps');
    FeeConcessions::propose($pema, '0.1', from: '2026-07-01');
    FeeConcessions::propose($pema, '0.1', type: 'Sibling');

    // Proposing needs fees.concession.manage: the principal may not.
    ActsInSchool::signedIn(School::query()->findOrFail($pema->school_id), FeeConcessions::userWith(School::query()->findOrFail($pema->school_id), Role::Principal));
    expect(fn () => FeeConcessions::propose($pema, type: 'Hardship'))->toThrow(AuthorizationException::class);
    expect(FeeConcession::query()->count())->toBe(3);
});

it('ends a concession before its first month, so it never applies', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = concessionSchool();
    $concession = FeeConcessions::approve($school, FeeConcessions::propose($pema, from: '2026-04-01'), $principal, $accountant);

    // Approved by mistake: ended before April, it is kept (ended, to_month the month before) and never applies.
    app(EndConcession::class)->handle($concession, null, 'Approved by mistake');
    FeeDues::generate($pema, '2026-05-05');

    expect(FeeChargeAdjustment::query()->count())->toBe(0)
        ->and($concession->fresh()?->only(['status', 'to_month']))->toEqual(['status' => ConcessionStatus::Ended, 'to_month' => CarbonImmutable::parse('2026-03-01')])
        // The same type may be proposed again from April.
        ->and(FeeConcessions::propose($pema, from: '2026-04-01')->status)->toBe(ConcessionStatus::Submitted);
});

it('ends a concession only with fees.concession.manage', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = concessionSchool();
    $concession = FeeConcessions::approve($school, FeeConcessions::propose($pema), $principal, $accountant);

    ActsInSchool::signedIn($school, $principal);
    expect(fn () => app(EndConcession::class)->handle($concession, CarbonImmutable::parse('2026-04-01'), 'Withdrawn'))->toThrow(AuthorizationException::class)
        ->and($concession->fresh()?->status)->toBe(ConcessionStatus::Approved);
});

it('takes a second concession adjustment of the same charge and concession, as a part cancellation writes one', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('adjustments are written straight to the table, with no journal');
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = concessionSchool();
    $concession = FeeConcessions::approve($school, FeeConcessions::propose($pema), $principal, $accountant);
    FeeDues::generate($pema, '2026-03-05');
    $first = FeeChargeAdjustment::query()->sole();
    $write = fn (int $ngultrum, ?string $reverses = null): FeeChargeAdjustment => DB::transaction(fn (): FeeChargeAdjustment => FeeChargeAdjustment::query()->create([
        'fee_charge_id' => $first->fee_charge_id, 'kind' => AdjustmentKind::Concession, 'amount' => Money::ngultrum($ngultrum), 'effective_on' => '2026-03-05',
        'reason' => 'Months kept', 'fee_concession_id' => $concession->id, 'reverses_adjustment_id' => $reverses, 'by_user_id' => $principal->id,
    ]));

    // Design 4.4: reverse the concession, then write it again for what is kept (as sms_app).
    $write(3_500, $first->id);
    $write(2_000);

    expect(FeeChargeAdjustment::query()->where('fee_concession_id', $concession->id)->count())->toBe(3);
});

it('refuses an adjustment of a charge with no fee enrolment', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('a charge written straight to the table, with no journal');
    booksOf(School::factory()->create());
    $charge = DB::transaction(fn (): FeeCharge => FeeCharge::factory()->create());

    expect(fn () => DB::transaction(fn () => FeeChargeAdjustment::factory()->create(['fee_charge_id' => $charge->id])))
        ->toThrow(QueryException::class, 'fee_charge_adjustments_not_over_settled: a charge is adjusted only with its fee enrolment');
});

it('refuses to end a concession before it starts once a charge carries it', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = concessionSchool();
    $concession = FeeConcessions::approve($school, FeeConcessions::propose($pema), $principal, $accountant);
    FeeDues::generate($pema, '2026-03-05');

    // March's charge carries it: it did apply, so it can only be ended from one of its months.
    expect(refusedWith(fn () => app(EndConcession::class)->handle($concession, null, 'Approved by mistake')))->toBe('to_month|fees.concession.already_applied')
        ->and($concession->fresh()?->status)->toBe(ConcessionStatus::Approved);
    app(EndConcession::class)->handle($concession, CarbonImmutable::parse('2026-03-01'), 'Approved by mistake');
    expect($concession->fresh()?->to_month?->toDateString())->toBe('2026-03-01');
});
