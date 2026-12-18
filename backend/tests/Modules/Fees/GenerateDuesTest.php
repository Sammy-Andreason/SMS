<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\CreateFeeCalendar;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\SaveInstalment;
use App\Modules\Fees\Actions\SetFeePlan;
use App\Modules\Fees\Actions\SettleLeaver;
use App\Modules\Fees\Actions\StartScheduleDraft;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Ledger\FeesCloseChecks;
use App\Modules\Fees\Ledger\FeesSubledgerChecks;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Ledger\Contracts\Finding;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Platform\Money\Money;
use App\Platform\Settings\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCalendars;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\LedgerChart;
use Tests\Support\LockOrder;
use Tests\Support\Money\ChecksBooksAfterEach;
use Tests\Support\Periods;
use Tests\Support\Postings;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('running twice adds nothing', function (): void {
    ['section' => $section] = FeeDues::school();
    $enrolment = FeeEnrolments::enrol($section);

    $first = FeeDues::generate($enrolment, '2026-11-15');
    $journals = JournalLine::query()->count();
    $again = FeeDues::generate($enrolment, '2026-11-15');

    // March to November, one monthly charge each; then nothing.
    expect($first->charges)->toBe(9)
        ->and($first->total->format())->toBe('Nu. 126,000.00')
        ->and($again->charges)->toBe(0)
        ->and(FeeCharge::query()->count())->toBe(9)
        ->and(JournalLine::query()->count())->toBe($journals);
});

it('a completed enrolment is still charged its last fee months, so monthly totals 168,000', function (): void {
    ['section' => $section] = FeeDues::school();
    $enrolment = FeeEnrolments::enrol($section);
    FeeDues::generate($enrolment, '2026-11-15');

    // Promoted in December: the year's enrolment is completed, and January and February are still its fee months.
    $enrolment->forceFill(['status' => EnrolmentStatus::Completed, 'left_on' => '2026-12-15'])->save();
    FeeDues::generate($enrolment, '2027-02-15');

    expect(FeeCharge::query()->where('enrolment_id', $enrolment->id)->count())->toBe(12)
        ->and(FeeDues::total($enrolment)->format())->toBe('Nu. 168,000.00');
});

it('the charge posts receivable against the head\'s income', function (): void {
    ['section' => $section] = FeeDues::school();
    $enrolment = FeeEnrolments::enrol($section);

    FeeDues::generate($enrolment, '2026-03-01');

    $charge = FeeCharge::query()->sole();
    $journal = app(SourceJournals::class)->journal(ChargeIssued::SOURCE_TYPE, $charge->id, ChargeIssued::EVENT);
    $lines = JournalLine::query()->where('journal_id', $journal?->id)->orderBy('line_no')->get();

    expect(FeeDues::rows($enrolment))->toBe([['TUI', '2026-03-01..2026-03-31', 1, 'Nu. 14,000.00', '2026-03-01', '2026-03-10']])
        ->and($charge->description)->toBe('Tuition, March 2026')
        ->and($charge->unit_amount?->format())->toBe('Nu. 14,000.00')
        ->and($journal?->entryDate->toDateString())->toBe('2026-03-01')
        ->and($lines->map(fn (JournalLine $line): array => [$line->account_id, $line->debit_amount->chhetrum, $line->credit_amount->chhetrum, $line->party_id])->all())->toBe([
            [LedgerChart::account('1200')->id, 1_400_000, 0, $enrolment->student_id],
            [FeeDues::head('TUI')->income_account_id, 0, 1_400_000, null],
        ])
        ->and(app(PartyBalances::class)->balance('fees.receivable', PartyKind::Student, $enrolment->student_id)->format())->toBe('Nu. 14,000.00');
});

it('dates a late charge the day it is made, never back in an earlier open month (ruling R-c)', function (): void {
    ['section' => $section] = FeeDues::school();
    $enrolment = FeeEnrolments::enrol($section);
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole());

    // First run on 5 April: March's and April's charges are made today and dated today, both due ten days on.
    FeeDues::generate($enrolment, '2026-04-05');

    expect(FeeDues::rows($enrolment))->toBe([
        ['TUI', '2026-03-01..2026-03-31', 1, 'Nu. 14,000.00', '2026-04-05', '2026-04-15'],
        ['TUI', '2026-04-01..2026-04-30', 1, 'Nu. 14,000.00', '2026-04-05', '2026-04-15'],
    ]);
});

it('writes nothing when the day it would date the charges is in a closed month, an earlier one open or not', function (): void {
    ['section' => $section] = FeeDues::school();
    $enrolment = FeeEnrolments::enrol($section);
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-04-01')->sole());

    // March is open, April closed: the charges would be dated 5 April, which the books refuse; all or nothing.
    $result = FeeDues::generate($enrolment, '2026-04-05');

    expect($result->noOpenMonth)->toBeTrue()
        ->and($result->charges)->toBe(0)
        ->and(FeeCharge::query()->count())->toBe(0)
        ->and(DB::table('journals')->count())->toBe(0);
});

it('creates the fee enrolment the first time it meets an enrolment', function (): void {
    ['section' => $section] = FeeDues::school();
    $enrolment = FeeEnrolments::enrol($section);
    expect(FeeEnrolment::query()->count())->toBe(0);

    FeeDues::generate($enrolment, '2026-03-05');

    $fe = FeeEnrolment::query()->sole();
    expect($fe->enrolment_id)->toBe($enrolment->id)
        ->and(FeeEnrolments::period($fe))->toBe(['2026-03-01', '2027-02-28', 'full_year'])
        ->and(FeeCharge::query()->count())->toBe(1);
});

it('charges a void enrolment nothing', function (): void {
    ['section' => $section] = FeeDues::school();
    $enrolment = FeeEnrolments::enrol($section);
    $enrolment->forceFill(['status' => EnrolmentStatus::Void])->save();

    expect(FeeDues::generate($enrolment, '2026-11-15')->charges)->toBe(0)
        ->and(FeeEnrolment::query()->count())->toBe(0);
});

it('charges nothing before the enrolment\'s first billable month, then dates it the day it is made (rulings R-a, I2)', function (): void {
    // Fees started in August; the annual plan's instalment is issued on 1 March, and March is still open.
    ['section' => $section] = FeeDues::school(startMonth: '2026-08-01');
    $enrolment = FeeEnrolments::enrol($section);
    FeeEnrolments::ensure($enrolment);
    FeeEnrolment::query()->sole()->plans()->sole()->forceFill(['plan' => 'annual'])->save();

    // Nothing on 31 July: the charge is not expected before its first month, so nothing is posted ahead of it.
    expect(FeeDues::generate($enrolment, '2026-07-31')->charges)->toBe(0);

    // August to February on the August run day, never on 1 March; due ten days on.
    FeeDues::generate($enrolment, '2026-08-05');
    expect(FeeDues::rows($enrolment))->toBe([['TUI', '2026-08-01..2027-02-28', 7, 'Nu. 98,000.00', '2026-08-05', '2026-08-15']]);
});

it('makes no fee enrolment for a year with nothing published (ruling R-b)', function (): void {
    ['section' => $section] = FeeDues::school(publish: false);
    $enrolment = FeeEnrolments::enrol($section);

    expect(FeeDues::generate($enrolment, '2026-03-05')->charges)->toBe(0)
        ->and(FeeEnrolment::query()->count())->toBe(0);
});

it('leaves no charge and no journal when a later post of the run is refused', function (): void {
    ['section' => $section] = FeeDues::school(prices: ['DEV' => 3_000]);
    $enrolment = FeeEnrolments::enrol($section);
    // Development's income account is one the books refuse a line on (a group account): its post, after tuition's
    // insert and post, fails.
    FeeDues::head('DEV')->forceFill(['income_account_id' => LedgerChart::account('4000')->id])->save();

    expect(fn () => FeeDues::generate($enrolment, '2026-03-01'))->toThrow(QueryException::class);
    expect(FeeCharge::query()->count())->toBe(0)
        ->and(DB::table('journals')->count())->toBe(0);
});

it('takes its locks in the plan\'s order: student, enrolment, fee enrolments, calendar, month', function (): void {
    ['section' => $section] = FeeDues::school();
    $enrolment = FeeEnrolments::enrol($section);
    $locks = LockOrder::record(fn () => FeeDues::generate($enrolment, '2026-03-01'));

    expect($locks)->toBe([
        'students key share', 'enrolments share', 'fee_enrolments update', 'fee_plan_instalments share', 'fiscal_periods share',
    ]);
});

it('charges the admission fee once per student, and the development fee once each year', function (): void {
    ['section' => $section, 'year' => $year] = FeeDues::school(prices: ['ADM' => 5_000, 'DEV' => 3_000]);
    $first = FeeEnrolments::enrol($section);
    FeeDues::generate($first, '2026-03-05');

    // The next year, with its calendar and prices (its first draft copies this year's); the student moves up.
    $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
    app(CreateFeeCalendar::class)->handle($next, null);
    $draft = app(StartScheduleDraft::class)->handle($next)->load(['lines', 'terms']);
    $lines = array_map(fn (array $line): array => ['head_id' => $line['head_id'], 'class_id' => $line['class_id'], 'amount' => $line['amount']], $draft->priceLines());
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2027-03-01'), $lines, $draft->rates());
    $first->forceFill(['status' => EnrolmentStatus::Completed, 'left_on' => '2026-12-15'])->save();
    $second = app(EnrolStudent::class)->handle($first->student, sectionIn($next, SchoolClass::query()->where('name', 'V')->sole(), 'B'), CarbonImmutable::parse('2027-03-01'));

    FeeDues::generate($second, '2027-03-05');

    expect(array_column(FeeDues::rows($first), 0))->toBe(['TUI', 'ADM', 'DEV'])
        ->and(array_column(FeeDues::rows($second), 0))->toBe(['TUI', 'DEV'])
        ->and(Enrolment::query()->count())->toBe(2);
});

it('blocks closing a month while a charge of it is still to be generated', function (): void {
    ['section' => $section] = FeeDues::school();
    $enrolment = FeeEnrolments::enrol($section);
    FeeEnrolments::enrol($section, 'Karma');
    $check = fn (string $month) => app(FeesCloseChecks::class)->forMonth(CarbonImmutable::parse($month))[0];

    // March: both students' tuition (one has no fee enrolment yet: the defaults count) is waiting.
    expect([$check('2026-03-01')->passed, $check('2026-03-01')->blocks, $check('2026-03-01')->message])
        ->toBe([false, true, trans_choice('fees.close.dues_waiting', 2, ['count' => 2])]);

    FeeDues::generate($enrolment, '2026-03-31');
    expect($check('2026-03-01')->message)->toBe(trans_choice('fees.close.dues_waiting', 1, ['count' => 1]));
    FeeDues::generate(Enrolment::query()->where('id', '!=', $enrolment->id)->sole(), '2026-03-31');

    // Generated: March passes. A month no instalment is issued in has nothing waiting either.
    expect($check('2026-03-01')->passed)->toBeTrue()
        ->and($check('2026-03-01')->message)->toBeNull()
        ->and($check('2027-04-01')->passed)->toBeTrue();
});

it('ties Fees receivable per student to their outstanding charges, both ways', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('a receivable line with no charge behind it, on purpose');
    ['section' => $section] = FeeDues::school();
    $enrolment = FeeEnrolments::enrol($section);
    FeeDues::generate($enrolment, '2026-03-01');
    $check = fn (): array => array_map(fn (Finding $finding): string => $finding->message, app(FeesSubledgerChecks::class)->checks()[0]->run());
    expect($check())->toBe([]);

    // A receivable line for a student with no charge, and one more for a student who has charges: both found.
    $stranger = (string) Str::uuid7();
    Postings::post(Postings::charge($stranger, 100, '2026-03-15'));
    Postings::post(Postings::charge($enrolment->student_id, 100, '2026-03-15'));

    expect($check())->toEqualCanonicalizing([
        __('fees.verify.receivable_differs', ['student' => $enrolment->student_id, 'outstanding' => 'Nu. 14,000.00', 'balance' => 'Nu. 14,001.00']),
        __('fees.verify.receivable_differs', ['student' => $stranger, 'outstanding' => 'Nu. 0.00', 'balance' => 'Nu. 1.00']),
    ]);
});

it('the close check watches the month a charge falls due in, not its calendar row\'s (I3)', function (): void {
    // Fees from August, annual plan: the annual row is issued on 1 March, but nothing falls due before August.
    ['section' => $section] = FeeDues::school(startMonth: '2026-08-01');
    FeeEnrolments::ensure(FeeEnrolments::enrol($section));
    FeeEnrolment::query()->sole()->plans()->sole()->forceFill(['plan' => 'annual'])->save();
    $check = fn (string $month) => app(FeesCloseChecks::class)->forMonth(CarbonImmutable::parse($month))[0];

    expect($check('2026-03-01')->passed)->toBeTrue()
        ->and($check('2026-07-01')->passed)->toBeTrue()
        ->and($check('2026-08-01')->passed)->toBeFalse()
        ->and($check('2026-08-01')->message)->toBe(trans_choice('fees.close.dues_waiting', 1, ['count' => 1]));
});

it('fails closed where charges exist but the books are not set up', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('the switch-over date is cleared on purpose');
    ['section' => $section] = FeeDues::school();
    FeeDues::generate(FeeEnrolments::enrol($section), '2026-03-01');
    LedgerChart::switchOverOn(null);
    app(Settings::class)->forget();

    $findings = array_map(fn (Finding $finding): string => $finding->message, app(FeesSubledgerChecks::class)->checks()[0]->run());
    expect($findings)->toBe([__('fees.verify.books_not_set_up')]);
});

it('the close check asked before the month ends says what cannot be generated yet (N3)', function (): void {
    ['section' => $section, 'year' => $year] = FeeDues::school();
    FeeEnrolments::enrol($section);
    // March's monthly row is issued on the 20th; on the 10th it cannot be generated yet, and still blocks the close.
    app(SaveInstalment::class)->handle(FeeCalendars::instalmentOf($year, FeePlan::Monthly, 1), CarbonImmutable::parse('2026-03-20'), CarbonImmutable::parse('2026-03-30'));
    Carbon::setTestNow('2026-03-10 10:00:00');

    $check = app(FeesCloseChecks::class)->forMonth(CarbonImmutable::parse('2026-03-01'))[0];
    expect($check->passed)->toBeFalse()
        ->and($check->message)->toBe(trans_choice('fees.close.dues_waiting_later', 1, ['count' => 1, 'later' => 1]));

    // Two of them: the plural names how many fall due later.
    FeeEnrolments::enrol($section, 'Karma');
    $two = app(FeesCloseChecks::class)->forMonth(CarbonImmutable::parse('2026-03-01'))[0];
    expect($two->message)->toBe('2 charges due by the month\'s end are still to be generated; 2 of them fall due later this month and cannot be generated before then.');
});

it('issues an instalment a price change falls inside as two charges, each posted, charged once and cancelled by month (re-review R3)', function (): void {
    ['section' => $section, 'year' => $year] = FeeDues::school();
    // Tuition Nu. 15,000 from October: the September to February half-year is September at 14,000 and October to
    // February at 15,000 (ruling I2, the go-live list's worked example: Nu. 89,000 as two charges).
    FeeDues::republish($year, '2026-10-01', 'TUI', Money::ngultrum(15_000));
    $pema = FeeEnrolments::enrol($section);
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));

    expect(FeeDues::rows($pema))->toBe([
        ['TUI', '2026-03-01..2026-08-31', 6, 'Nu. 84,000.00', '2026-11-15', '2026-11-25'],
        ['TUI', '2026-09-01..2026-09-30', 1, 'Nu. 14,000.00', '2026-11-15', '2026-11-25'],
        ['TUI', '2026-10-01..2027-02-28', 5, 'Nu. 75,000.00', '2026-11-15', '2026-11-25'],
    ]);
    [, $september, $later] = FeeCharge::query()->where('enrolment_id', $pema->id)->orderBy('covers_from')->get()->all();
    // One instalment: the same row of the calendar, each part its own P1 journal.
    expect($september->fee_plan_instalment_id)->toBe($later->fee_plan_instalment_id)
        ->and(app(SourceJournals::class)->journal(ChargeIssued::SOURCE_TYPE, $september->id, ChargeIssued::EVENT))->not->toBeNull()
        ->and(app(SourceJournals::class)->journal(ChargeIssued::SOURCE_TYPE, $later->id, ChargeIssued::EVENT))->not->toBeNull();

    // A month charged is never charged again: a second run adds nothing.
    expect(FeeDues::generate($pema, '2026-11-15')->charges)->toBe(0)
        ->and(FeeCharge::query()->where('enrolment_id', $pema->id)->count())->toBe(3);

    // Leaving on 10 November keeps November: December to February go from the second part, by month.
    app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => '2026-11-10'], Student::query()->findOrFail($pema->student_id));
    expect(app(SettleLeaver::class)->handle(FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole(), 'Left on 10 November'))->toBe(1);
    expect(FeeChargeAdjustment::query()->where('kind', AdjustmentKind::Cancellation)->get()->map(fn (FeeChargeAdjustment $a): array => [$a->fee_charge_id, $a->amount->format(), $a->months_from?->toDateString()])->all())
        ->toBe([[$later->id, 'Nu. 45,000.00', '2026-12-01']]);
});
