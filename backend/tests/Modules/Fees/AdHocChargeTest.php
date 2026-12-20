<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\AddAdHocCharge;
use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\SetFeePlan;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Posting\ConcessionApplied;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\People\Models\Enrolment;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\DepositReleases;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\FeeRace;
use Tests\Support\LedgerChart;
use Tests\Support\LockOrder;
use Tests\Support\Money\ChecksBooksAfterEach;
use Tests\Support\Periods;
use Tests\Support\RaceHolder;

/*
 * A charge added by hand (design 3.6, `source = ad_hoc`; D24: a late fee is added this way): any live head but the
 * opening balance's, an amount, a due day, a description; issued today and posted like any other (P1), and the
 * student's advance applied to it (D16). It covers no months unless it is given both ends. fees.charge.adjust.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** Adds Nu. $ngultrum of $code for $enrolment, due $due. */
function ahAdd(Enrolment $enrolment, string $code = 'MIS', int $ngultrum = 500, string $due = '2026-11-30', string $description = 'Late fee, October', ?string $from = null, ?string $to = null, ?string $id = null): FeeCharge
{
    return app(AddAdHocCharge::class)->handle($enrolment->student_id, $enrolment->id, FeeDues::head($code)->id, Money::ngultrum($ngultrum), CarbonImmutable::parse($due), $description,
        $from === null ? null : CarbonImmutable::parse($from), $to === null ? null : CarbonImmutable::parse($to), $id);
}

it('adds a one-off charge that posts like any other', function (): void {
    ['pema' => $pema] = FeePayments::school();

    $charge = ahAdd($pema, description: '  Late fee, October ');

    $head = FeeDues::head('MIS');
    expect([$charge->source, $charge->basis, $charge->fee_head_id, $charge->amount->format(), $charge->issued_on->toDateString(), $charge->due_on->toDateString(), $charge->description])
        ->toBe([ChargeSource::AdHoc, FeeBasis::AdHoc, $head->id, 'Nu. 500.00', '2026-11-15', '2026-11-30', 'Late fee, October'])
        ->and([$charge->covers_from, $charge->covers_to, $charge->months, $charge->fee_plan_instalment_id, $charge->origin_type])->toBe([null, null, null, null, null])
        ->and(Outstanding::of([$charge])[$charge->id]->format())->toBe('Nu. 500.00');

    // P1: receivable debited for Pema, the head's income account credited, on the day it is added.
    $journal = app(SourceJournals::class)->journal('fees.charge', $charge->id, 'issued');
    $lines = JournalLine::query()->where('journal_id', $journal?->id)->orderBy('line_no')->get()
        ->map(fn (JournalLine $line): array => [$line->account_id, $line->debit_amount->format(), $line->credit_amount->format(), $line->party_id])->all();
    expect($journal?->entryDate->toDateString())->toBe('2026-11-15')
        ->and($lines)->toBe([
            [LedgerChart::account('1200')->id, 'Nu. 500.00', 'Nu. 0.00', $pema->student_id],
            [$head->income_account_id, 'Nu. 0.00', 'Nu. 500.00', null],
        ])
        ->and(app(PartyBalances::class)->balance('fees.receivable', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 14,500.00');

    $event = AuditEvent::query()->where('action', AddAdHocCharge::AUDIT)->sole();
    expect($event->subject_id)->toBe($charge->id)
        ->and($event->after)->toMatchArray(['amount' => 50_000, 'head' => 'MIS', 'due_on' => '2026-11-30']);
});

it('applies the student\'s advance to it', function (): void {
    ['pema' => $pema] = FeePayments::school();
    FeePayments::record([[$pema->student_id, 20_000]]);

    $charge = ahAdd($pema);

    expect(FeeAllocation::query()->where('at_receipt', false)->sole()->amount->format())->toBe('Nu. 500.00')
        ->and(Outstanding::of([$charge])[$charge->id]->format())->toBe('Nu. 0.00')
        ->and(Outstanding::advancePerStudent()[$pema->student_id]->format())->toBe('Nu. 5,500.00');
});

it('covers months only when given both, from the first of the first to the last of the last', function (): void {
    ['pema' => $pema] = FeePayments::school();

    $covered = ahAdd($pema, 'TUI', 14_000, description: 'Tuition, December 2026 (by hand)', from: '2026-12-10', to: '2026-12-20');
    expect([$covered->covers_from?->toDateString(), $covered->covers_to?->toDateString(), $covered->months])->toBe(['2026-12-01', '2026-12-31', null])
        ->and(refusedWith(fn () => ahAdd($pema, from: '2026-12-01')))->toBe('covers_to|fees.adhoc.covers_both')
        ->and(refusedWith(fn () => ahAdd($pema, to: '2026-12-01')))->toBe('covers_from|fees.adhoc.covers_both')
        ->and(refusedWith(fn () => ahAdd($pema, from: '2026-12-01', to: '2026-11-01')))->toBe('covers_to|fees.adhoc.covers_order');
});

it('any charge of a once head stands for it, one added by hand too', function (): void {
    ['section' => $section] = FeeDues::school(prices: ['DEV' => 3_000]);
    $pema = FeeEnrolments::enrol($section, 'Pema');

    ahAdd($pema, 'DEV', 3_000, description: 'Development, 2026');
    FeeDues::generate($pema, '2026-03-01');

    // Generation made March's tuition and no Development of its own (ruling C5a M3).
    expect(FeeCharge::query()->where('enrolment_id', $pema->id)->with('head')->orderBy('id')->get()->map(fn (FeeCharge $c): array => [$c->head->code, $c->source])->all())
        ->toBe([['DEV', ChargeSource::AdHoc], ['TUI', ChargeSource::Schedule]]);
});

it('refuses what it cannot charge', function (): void {
    ['pema' => $pema, 'section' => $section] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $mis = FeeDues::head('MIS')->id;
    $add = fn (string $student, string $enrolment, string $head, int $chhetrum = 50_000, string $due = '2026-11-30', string $description = 'Late fee') => fn () => app(AddAdHocCharge::class)
        ->handle($student, $enrolment, $head, Money::chhetrum($chhetrum), CarbonImmutable::parse($due), $description);

    $archived = FeeHead::factory()->create(['code' => 'OLD', 'archived_at' => now()]);
    expect(refusedWith($add($pema->student_id, $pema->id, $mis, description: '   ')))->toBe('description|fees.adhoc.description_required')
        ->and(refusedWith($add($pema->student_id, $pema->id, $mis, 0)))->toBe('amount|fees.adhoc.amount_positive')
        ->and(refusedWith($add($pema->student_id, $pema->id, $mis, due: '2026-11-14')))->toBe('due_on|fees.adhoc.due_before_today')
        ->and(refusedWith($add($pema->student_id, $pema->id, $archived->id)))->toBe('fee_head_id|fees.adhoc.head_unknown')
        ->and(refusedWith($add($pema->student_id, $pema->id, FeeHead::query()->where('system_key', FeeHead::OPENING_BALANCE)->sole()->id)))->toBe('fee_head_id|fees.adhoc.head_unknown')
        ->and(refusedWith($add($pema->student_id, $pema->id, 'not-a-uuid')))->toBe('fee_head_id|fees.adhoc.head_unknown')
        // Another student's enrolment, and an unknown student.
        ->and(refusedWith($add($pema->student_id, $karma->id, $mis)))->toBe('enrolment_id|fees.adhoc.enrolment_unknown')
        ->and(refusedWith($add((string) Str::uuid7(), $pema->id, $mis)))->toBe('student_id|fees.adhoc.student_unknown')
        ->and(FeeCharge::query()->where('source', ChargeSource::AdHoc)->count())->toBe(0);

    // Today's month closed: the books refuse it, and nothing is written.
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());
    expect(refusedWith($add($pema->student_id, $pema->id, $mis)))->toBe('entry_date|ledger.period_closed')
        ->and(FeeCharge::query()->where('source', ChargeSource::AdHoc)->count())->toBe(0);
});

it('needs fees.charge.adjust', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();

    foreach ([Role::Principal, Role::SchoolAdmin, Role::Facilitator] as $role) {
        ActsInSchool::none();
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(fn () => ahAdd($pema))->toThrow(AuthorizationException::class);
    }
    ActsInSchool::none();
    ActsInSchool::asSupport($school);
    expect(fn () => ahAdd($pema))->toThrow(AuthorizationException::class)
        ->and(FeeCharge::query()->where('source', ChargeSource::AdHoc)->count())->toBe(0);
});

it('takes a charge writer\'s locks in the plan\'s order', function (): void {
    ['pema' => $pema] = FeePayments::school();
    FeePayments::record([[$pema->student_id, 20_000]]);

    $locks = LockOrder::record(fn () => ahAdd($pema));

    // Design 5.5: the student, the enrolment and the head (read FOR SHARE before a fee enrolment is made), the fee
    // enrolments, the payments holding advance (step 6), the month.
    expect(array_slice($locks, 0, 6))->toBe(['students key share', 'enrolments share', 'fee_heads share', 'fee_enrolments update', 'fee_payments update', 'fiscal_periods share']);
});

it('a resent save returns the same charge, and another payload under its id is refused', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $id = (string) Str::uuid7();

    $first = ahAdd($pema, id: $id);
    // The same form submitted again (a lost response, a double click), the next day too: the same charge, no second P1.
    Carbon::setTestNow('2026-11-16 10:00:00');
    $again = ahAdd($pema, id: $id);
    expect($again->id)->toBe($id)->and($first->id)->toBe($id)
        ->and(FeeCharge::query()->where('source', ChargeSource::AdHoc)->count())->toBe(1)
        ->and(Journal::query()->where('source_type', 'fees.charge')->where('source_id', $id)->count())->toBe(1)
        ->and(AuditEvent::query()->where('action', AddAdHocCharge::AUDIT)->count())->toBe(1);

    // Another payload under the same id is refused as changed; an id that is no UUID as invalid.
    expect(refusedWith(fn () => ahAdd($pema, ngultrum: 600, id: $id)))->toBe('form|fees.adhoc.changed')
        ->and(refusedWith(fn () => ahAdd($pema, description: 'Late fee, November', id: $id)))->toBe('form|fees.adhoc.changed')
        ->and(refusedWith(fn () => ahAdd($pema, id: 'not-a-uuid')))->toBe('form|fees.adhoc.id_invalid')
        ->and(FeeCharge::query()->where('source', ChargeSource::AdHoc)->count())->toBe(1);
});

/*
 * The rollback-then-retry path (C9 review N3): the same form's charge committed by another request while this one
 * was inserting it. That one's insert holds the id's key until it commits; this insert then breaks it, rolls back,
 * and FormId::answer() reads the row now there: the same submission, so it is returned, posting nothing more.
 */
it('answers a resend that committed while it was saving with the charge saved', function (): void {
    FeeRace::run(function (FeeRace $r): void {
        $pema = $r->enrolment('Pema');
        $id = (string) Str::uuid7();

        // Another request saving the same form: its insert of the charge, held for a moment before it commits.
        $holder = RaceHolder::start('fees_adhoc_resend_holder', <<<'PHP'
            $pdo->prepare("insert into fee_charges (id, school_id, student_id, enrolment_id, fee_head_id, source, basis, amount, issued_on, due_on, description, created_at, updated_at)
                values (?, ?, ?, ?, ?, 'ad_hoc', 'ad_hoc', 50000, '2026-11-15', '2026-11-30', 'Lost library book', now(), now())")
                ->execute([$c['id'], $c['school'], $c['student'], $c['enrolment'], $c['head']]);
            echo 'saving';
            PHP, ['school' => $r->school->id, 'id' => $id, 'student' => $pema->student_id, 'enrolment' => $pema->id, 'head' => $r->tuition->id]);

        $charge = app(AddAdHocCharge::class)->handle($pema->student_id, $pema->id, $r->tuition->id, Money::ngultrum(500), CarbonImmutable::parse('2026-11-30'), ' Lost library book ', id: $id);

        expect($holder->output())->toBe('saving')
            ->and($charge->id)->toBe($id)
            ->and(FeeCharge::query()->count())->toBe(1)
            // This request posted nothing: its P1 rolled back with its insert.
            ->and(DB::table('journals')->where('source_type', 'fees.charge')->count())->toBe(0);
    });
});

it('refuses a form id another school\'s charge holds, after the rollback', function (): void {
    ['section' => $section] = FeeDues::school();
    [, $b] = twoSchools();
    $other = inSchool($b, fn (): FeeCharge => FeeCharge::factory()->create());
    ChecksBooksAfterEach::leaveUnchecked('another school\'s factory charge, which has no journal');
    $pema = FeeEnrolments::enrol($section, 'Pema');

    expect(refusedWith(fn () => app(AddAdHocCharge::class)->handle($pema->student_id, $pema->id, FeeDues::head('MIS')->id, Money::ngultrum(500), CarbonImmutable::parse('2026-11-30'), 'Lost library book', id: $other->id)))
        ->toBe('form|fees.adhoc.id_invalid')
        ->and(FeeCharge::query()->where('student_id', $pema->student_id)->count())->toBe(0);
});

/**
 * The concession adjustments on $charge as [amount, concession id, made by, reason], in the order written.
 *
 * @return list<array{string, string|null, string, string}>
 */
function ahConcessions(FeeCharge $charge): array
{
    return array_values(FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->where('kind', AdjustmentKind::Concession)->orderBy('id')->get()
        ->map(fn (FeeChargeAdjustment $row): array => [$row->amount->format(), $row->fee_concession_id, $row->by_user_id, $row->reason])->all());
}

it('a charge added by hand for months takes the approved concessions on its head in force for its first month (full test walk 2, Major 2)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeDues::generate($pema, '2026-11-01');
    $issued = FeeDues::total($pema)->format();

    // The sibling is noticed after billing: a quarter off tuition from March, approved once the charges are made.
    // They stay as they are (D13).
    $quarter = FeeConcessions::approve($school, FeeConcessions::propose($pema), $principal, $accountant);
    expect(FeeDues::total($pema)->format())->toBe($issued)
        ->and(FeeChargeAdjustment::query()->where('kind', AdjustmentKind::Concession)->count())->toBe(0);

    // The way through: cancel November's charge and add it again by hand for its month.
    app(CancelCharge::class)->handle(FeeCancellations::chargeFor($pema, '2026-11-01'), null, null, 'Billed before the concession');
    $id = (string) Str::uuid7();
    $charge = ahAdd($pema, 'TUI', 14_000, description: 'Tuition, November 2026', from: '2026-11-01', to: '2026-11-01', id: $id);

    $adjustment = FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->sole();
    $student = $pema->student_id;
    expect(ahConcessions($charge))->toBe([['Nu. 3,500.00', $quarter->id, $principal->id, 'Merit scholarship']])
        ->and($adjustment->effective_on->toDateString())->toBe('2026-11-15')
        ->and(Outstanding::of([$charge])[$charge->id]->format())->toBe('Nu. 10,500.00')
        // P1 in full, then P3 for the concession: the receivable is left with what is owed.
        ->and(DepositReleases::journal(ChargeIssued::SOURCE_TYPE, $charge->id, ChargeIssued::EVENT))->toBe([
            ['1200', 'Nu. 14,000.00', 'Nu. 0.00', $student],
            ['4010', 'Nu. 0.00', 'Nu. 14,000.00', null],
        ])
        ->and(DepositReleases::journal(ConcessionApplied::SOURCE_TYPE, $adjustment->id, ConcessionApplied::EVENT))->toBe([
            ['4100', 'Nu. 3,500.00', 'Nu. 0.00', null],
            ['1200', 'Nu. 0.00', 'Nu. 3,500.00', $student],
        ]);

    // A resent save is the same charge: no second concession, no journal more.
    $journals = Journal::query()->count();
    expect(ahAdd($pema, 'TUI', 14_000, description: 'Tuition, November 2026', from: '2026-11-01', to: '2026-11-01', id: $id)->id)->toBe($charge->id)
        ->and(ahConcessions($charge))->toHaveCount(1)
        ->and(Journal::query()->count())->toBe($journals);
});

it('takes a fixed concession for each month covered, after a percentage one, and none where no concession is in force', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    $quarter = FeeConcessions::approve($school, FeeConcessions::propose($pema), $principal, $accountant);
    // Nu. 1,000 a month in December and January only; one from February; one never approved.
    $fixed = FeeConcessions::approve($school, FeeConcessions::propose($pema, null, 1_000, '2026-12-01', '2027-01-01', type: 'Sibling'), $principal, $accountant);
    FeeConcessions::approve($school, FeeConcessions::propose($pema, '0.5', from: '2027-02-01', type: 'Staff child'), $principal, $accountant);
    FeeConcessions::propose($pema, '0.1', type: 'Hardship');

    // December to February, Nu. 42,000: a quarter of it, then Nu. 1,000 for each of December and January.
    $three = ahAdd($pema, 'TUI', 42_000, description: 'Tuition, December 2026 to February 2027', from: '2026-12-01', to: '2027-02-01');
    expect(ahConcessions($three))->toBe([
        ['Nu. 10,500.00', $quarter->id, $principal->id, 'Merit scholarship'],
        ['Nu. 2,000.00', $fixed->id, $principal->id, 'Merit scholarship'],
    ])->and(Outstanding::of([$three])[$three->id]->format())->toBe('Nu. 29,500.00');

    // None: a charge with no months (a concession runs from a month to a month), another head's charge, and the
    // amounts never come to more than the charge.
    $noMonths = ahAdd($pema, 'TUI', 14_000, description: 'Tuition owed from last year');
    $other = ahAdd($pema, 'MIS', 500, from: '2026-12-01', to: '2026-12-01');
    // A second charge for December takes the quarter of its own amount, and no more of the fixed Nu. 1,000 a month:
    // December's charge above carries that already (review I1).
    $small = ahAdd($pema, 'TUI', 1_200, description: 'Tuition, the rest of December', from: '2026-12-01', to: '2026-12-01');
    expect(ahConcessions($noMonths))->toBe([])
        ->and(ahConcessions($other))->toBe([])
        ->and(ahConcessions($small))->toBe([['Nu. 300.00', $quarter->id, $principal->id, 'Merit scholarship']])
        ->and(Outstanding::of([$small])[$small->id]->format())->toBe('Nu. 900.00');
});

it('never takes more than the charge: a fixed concession takes what the one before it left', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    $quarter = FeeConcessions::approve($school, FeeConcessions::propose($pema), $principal, $accountant);
    $fixed = FeeConcessions::approve($school, FeeConcessions::propose($pema, null, 1_000, '2026-12-01', type: 'Sibling'), $principal, $accountant);

    $small = ahAdd($pema, 'TUI', 1_200, description: 'Tuition, part of December', from: '2026-12-01', to: '2026-12-01');
    expect(ahConcessions($small))->toBe([
        ['Nu. 300.00', $quarter->id, $principal->id, 'Merit scholarship'],
        ['Nu. 900.00', $fixed->id, $principal->id, 'Merit scholarship'],
    ])->and(Outstanding::of([$small])[$small->id]->isZero())->toBeTrue();
});

it('gives a fixed concession once a month: only for the months no other charge in force carries it for (review I1)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    $fixed = FeeConcessions::approve($school, FeeConcessions::propose($pema, null, 1_000, '2026-11-01', type: 'Sibling'), $principal, $accountant);
    $one = fn (int $ngultrum): array => [[Money::ngultrum($ngultrum)->format(), $fixed->id, $principal->id, 'Merit scholarship']];

    // November's generated charge carries it: a top-up for November takes none.
    FeeDues::generate($pema, '2026-11-01');
    $generated = FeeCancellations::chargeFor($pema, '2026-11-01');
    expect(ahConcessions($generated))->toBe($one(1_000))
        ->and(ahConcessions(ahAdd($pema, 'TUI', 2_000, description: 'Tuition, November, the rest', from: '2026-11-01', to: '2026-11-01')))->toBe([]);

    // A charge reaching past November takes it for the months after it only: December and January.
    $three = ahAdd($pema, 'TUI', 42_000, description: 'Tuition, November 2026 to January 2027', from: '2026-11-01', to: '2027-01-01');
    expect(ahConcessions($three))->toBe($one(2_000));

    // The rule reads charges, not months (ruling R259): the three months' charge covers November and carries the
    // concession, so with the generated charge cancelled a November added again still takes none. Never too much.
    app(CancelCharge::class)->handle($generated, null, null, 'Billed twice');
    expect(ahConcessions(ahAdd($pema, 'TUI', 14_000, description: 'Tuition, November 2026', from: '2026-11-01', to: '2026-11-01')))->toBe([]);

    // With every other charge of the months cancelled, it is given again.
    app(CancelCharge::class)->handle($three, null, null, 'Billed twice');
    expect(ahConcessions(ahAdd($pema, 'TUI', 28_000, description: 'Tuition, December 2026 and January 2027', from: '2026-12-01', to: '2027-01-01')))->toBe($one(2_000));
});

it('cancels part of a charge added by hand with its own concession: the concession is kept by share and the books tie (review M1)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    $fixed = FeeConcessions::approve($school, FeeConcessions::propose($pema, null, 1_000, '2026-12-01', type: 'Sibling'), $principal, $accountant);
    $three = ahAdd($pema, 'TUI', 42_000, description: 'Tuition, December 2026 to February 2027', from: '2026-12-01', to: '2027-02-01');
    expect(ahConcessions($three))->toBe([['Nu. 3,000.00', $fixed->id, $principal->id, 'Merit scholarship']])
        ->and(Outstanding::of([$three])[$three->id]->format())->toBe('Nu. 39,000.00');

    // A charge added by hand counts no months, so a month of it is cancelled by its amount: the concession is taken
    // back whole and written again for the share of the charge that is kept (Nu. 3,000 by 28,000 of 42,000).
    expect(fn () => app(CancelCharge::class)->handle($three, null, CarbonImmutable::parse('2027-02-01'), 'Leaves for February'))->toThrow(FieldError::class, 'fees.cancel.no_months');
    app(CancelCharge::class)->handle($three, Money::ngultrum(14_000), null, 'Leaves for February');
    $inForce = Outstanding::inForce()->where('fee_charge_adjustments.fee_charge_id', $three->id)->orderBy('fee_charge_adjustments.id')->get()
        ->map(fn (FeeChargeAdjustment $row): array => [$row->kind->value, $row->amount->format(), $row->fee_concession_id])->all();
    expect($inForce)->toBe([['cancellation', 'Nu. 14,000.00', null], ['concession', 'Nu. 2,000.00', $fixed->id]])
        ->and(Outstanding::of([$three])[$three->id]->format())->toBe('Nu. 26,000.00')
        ->and(app(PartyBalances::class)->balance('fees.receivable', PartyKind::Student, $pema->student_id)->format())->toBe('Nu. 26,000.00')
        ->and(FeeCancellations::net(FeeDues::head('TUI')->income_account_id))->toBe('Nu. 28,000.00')
        ->and(FeeCancellations::net(FeeDues::head('TUI')->concession_account_id))->toBe('-Nu. 2,000.00');

    // It still covers the three months and carries the concession, so a second charge for February takes none.
    expect(ahConcessions(ahAdd($pema, 'TUI', 14_000, description: 'Tuition, February 2027', from: '2027-02-01', to: '2027-02-01')))->toBe([]);

    // Cancelled whole, it carries none: the months added again take it in full.
    app(CancelCharge::class)->handle($three, null, null, 'Added again');
    expect(Outstanding::of([$three])[$three->id]->isZero())->toBeTrue()
        ->and(ahConcessions(ahAdd($pema, 'TUI', 28_000, description: 'Tuition, December 2026 and January 2027', from: '2026-12-01', to: '2027-01-01')))
        ->toBe([['Nu. 2,000.00', $fixed->id, $principal->id, 'Merit scholarship']]);
});

it('gives a fixed concession again for the months a cancellation by month took of the charge that carried it (review I1)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    $fixed = FeeConcessions::approve($school, FeeConcessions::propose($pema, null, 1_000, '2026-09-01', type: 'Sibling'), $principal, $accountant);
    // Half-yearly, set in October: September to February in one charge, carrying Nu. 6,000 of the concession.
    Carbon::setTestNow('2026-10-20 10:00:00');
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    Carbon::setTestNow('2026-11-15 10:00:00');
    $half = FeeCancellations::chargeFor($pema, '2026-09-01');
    expect(ahConcessions($half))->toHaveCount(1)->and(ahConcessions($half)[0][0])->toBe('Nu. 6,000.00');

    // January and February cancelled by month (issued last month, so the principal approves).
    $request = app(CancelCharge::class)->handle($half, null, CarbonImmutable::parse('2027-01-01'), 'Away from January');
    FeeCancellations::approve($school, $request instanceof FeeAdjustmentRequest ? $request : throw new LogicException('Cancelled at once.'), $principal, $accountant);

    // December is still the half-year's: none. January and February are no longer: Nu. 1,000 each.
    expect(ahConcessions(ahAdd($pema, 'TUI', 3_000, description: 'Tuition, December, the rest', from: '2026-12-01', to: '2026-12-01')))->toBe([])
        ->and(ahConcessions(ahAdd($pema, 'TUI', 42_000, description: 'Tuition, December 2026 to February 2027', from: '2026-12-01', to: '2027-02-01')))
        ->toBe([['Nu. 2,000.00', $fixed->id, $principal->id, 'Merit scholarship']]);
});
