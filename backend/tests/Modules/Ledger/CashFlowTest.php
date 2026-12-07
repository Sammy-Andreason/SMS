<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Ledger\Actions\PostOpeningJournal;
use App\Modules\Ledger\Actions\RecordOutstandingItems;
use App\Modules\Ledger\Actions\ReverseJournal;
use App\Modules\Ledger\Actions\SaveOpeningFigures;
use App\Modules\Ledger\Actions\VoidOutstandingItems;
use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Livewire\Reports;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\OutstandingDirection;
use App\Modules\Ledger\Queries\CashFlowReads;
use App\Modules\Ledger\Reports\CashFlowStatement;
use App\Modules\Ledger\Reports\LedgerReport;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\Postings;

/*
 * The cash flow statement by the direct method (design 8.3 with the B1 amendment; plan G2; D50): the non-money lines of
 * every journal in the range with a line on a money account, by activity. Opening journals, the outstanding items at
 * switch-over and their reversals are not cash movements of the period: they are left out of the sections and folded
 * into "Cash and bank at the start", so the start plus the net change is the end; the last row is the difference from
 * the money accounts, which must be nothing.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-05-10 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** A school with its 2027 books, switched over on 1 January 2027, its accountant signed in. */
function cfBooks(): School
{
    $school = School::factory()->create();
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    booksOf($school);
    ActsInSchool::signedIn($school, $accountant);

    return $school;
}

/**
 * The cash flow statement's rows for $from to $to as [row_kind, name, amount as text or null].
 *
 * @return list<array{string, string, string|null}>
 */
function cfRows(string $from, string $to): array
{
    $text = [];
    foreach (app(ReportRegistry::class)->get(CashFlowStatement::KEY)->rows(['from' => $from, 'to' => $to]) as $row) {
        $kind = $row['row_kind'] ?? null;
        $name = $row['name'] ?? null;
        $amount = $row['amount'] ?? null;
        if (! is_string($kind) || ! is_string($name)) {
            throw new RuntimeException('A row came back in another shape.');
        }
        $text[] = [$kind, $name, $amount instanceof Money ? $amount->formatShort() : null];
    }

    return $text;
}

/**
 * The amount text of the row named $name, or false when there is none.
 *
 * @param  list<array{string, string, string|null}>  $rows
 */
function cfAmount(array $rows, string $name): string|false|null
{
    foreach ($rows as $row) {
        if ($row[1] === $name) {
            return $row[2];
        }
    }

    return false;
}

/**
 * The names of the line rows (the sections' contents).
 *
 * @param  list<array{string, string, string|null}>  $rows
 * @return list<string>
 */
function cfLines(array $rows): array
{
    return array_values(array_map(fn (array $row): string => $row[1], array_filter($rows, fn (array $row): bool => $row[0] === 'line' && ! in_array($row[1], [__('ledger.cash_flow.start')], true))));
}

/** The bank's opening Nu. 300,000 against owner's capital, as an opening journal on 1 January 2027. */
function cfOpening(): void
{
    Postings::post(Postings::request([
        Postings::line('1100', Side::Debit, 30_000_000),
        Postings::line('3000', Side::Credit, 30_000_000),
    ], '2027-01-01', kind: PostingKind::Opening));
}

it('net cash flow equals the change in money accounts', function (): void {
    cfBooks();
    cfOpening();
    $pema = (string) Str::uuid7();
    Postings::post(Postings::charge($pema, 5_000_000, '2027-02-01'));
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 4_000_000), Postings::line('fees.receivable', Side::Credit, 4_000_000, $pema)], '2027-02-10'));
    Postings::post(Postings::request([Postings::line('1010', Side::Debit, 50_000), Postings::line('4220', Side::Credit, 50_000)], '2027-02-11'));
    Postings::post(Postings::request([Postings::line('5010', Side::Debit, 1_500_000), Postings::line('1100', Side::Credit, 1_500_000)], '2027-02-20'));
    // A journal with two money lines and one non-money line is counted once.
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 20_000), Postings::line('1010', Side::Debit, 10_000), Postings::line('4220', Side::Credit, 30_000)], '2027-02-21'));
    // Outside the range.
    Postings::post(Postings::request([Postings::line('5010', Side::Debit, 100_000), Postings::line('1100', Side::Credit, 100_000)], '2027-03-01'));

    $from = CarbonImmutable::parse('2027-02-01');
    $to = CarbonImmutable::parse('2027-02-28');
    $net = Money::sum(array_map(fn (array $line): Money => $line['credit']->minusAllowingNegative($line['debit']), CashFlowReads::nonMoneyLines($from, $to)));
    expect(CashFlowReads::moneyChange($from, $to)->formatShort())->toBe('25,800')
        ->and($net->formatShort())->toBe('25,800');

    $rows = cfRows('2027-02-01', '2027-02-28');
    expect(cfAmount($rows, __('ledger.cash_flow.net_change')))->toBe('25,800')
        ->and(cfAmount($rows, __('ledger.cash_flow.start')))->toBe('300,000')
        ->and(cfAmount($rows, __('ledger.cash_flow.end')))->toBe('325,800')
        ->and(cfAmount($rows, __('ledger.cash_flow.difference')))->toBe('0')
        ->and($rows[count($rows) - 1][1])->toBe(__('ledger.cash_flow.difference'));
});

it('a transfer between money accounts does not appear', function (): void {
    cfBooks();
    cfOpening();
    Postings::post(Postings::request([Postings::line('1020', Side::Debit, 500_000), Postings::line('1100', Side::Credit, 500_000)], '2027-02-05'));

    $rows = cfRows('2027-02-01', '2027-02-28');
    expect(cfLines($rows))->toBe([])
        ->and(CashFlowReads::nonMoneyLines(CarbonImmutable::parse('2027-02-01'), CarbonImmutable::parse('2027-02-28')))->toBe([])
        ->and(cfAmount($rows, __('ledger.cash_flow.net_change')))->toBe('0')
        ->and(cfAmount($rows, __('ledger.cash_flow.start')))->toBe('300,000')
        ->and(cfAmount($rows, __('ledger.cash_flow.end')))->toBe('300,000')
        ->and(cfAmount($rows, __('ledger.cash_flow.difference')))->toBe('0');
});

it('an opening journal does not appear', function (): void {
    cfBooks();
    cfOpening();

    $from = CarbonImmutable::parse('2027-01-01');
    $to = CarbonImmutable::parse('2027-01-31');
    expect(CashFlowReads::nonMoneyLines($from, $to))->toBe([])
        ->and(CashFlowReads::moneyChange($from, $to)->isZero())->toBeTrue()
        ->and(cfLines(cfRows('2027-01-01', '2027-01-31')))->not->toContain("Owner's capital")->toBe([]);
});

it('in the switch-over month the start plus the net change equals the end', function (): void {
    cfBooks();
    cfOpening();
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 1_200_000), Postings::line('4220', Side::Credit, 1_200_000)], '2027-01-10'));

    $rows = cfRows('2027-01-01', '2027-01-31');
    expect(cfAmount($rows, __('ledger.cash_flow.start')))->toBe('300,000')
        ->and(cfAmount($rows, __('ledger.cash_flow.net_change')))->toBe('12,000')
        ->and(cfAmount($rows, __('ledger.cash_flow.end')))->toBe('312,000')
        ->and(cfAmount($rows, __('ledger.cash_flow.difference')))->toBe('0');
});

it('a fee receipt appears as fees received and a bill payment as paid to suppliers', function (): void {
    cfBooks();
    cfOpening();
    $pema = (string) Str::uuid7();
    Postings::post(Postings::charge($pema, 3_000_000, '2027-02-01'));
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 2_000_000), Postings::line('fees.receivable', Side::Credit, 2_000_000, $pema)], '2027-02-03'));
    // A payment in advance is fees received too.
    Postings::post(Postings::request([Postings::line('1010', Side::Debit, 500_000), new PostingLine(AccountRef::mapping('fees.advance'), Side::Credit, Money::chhetrum(500_000), new PartyRef(PartyKind::Student, $pema))], '2027-02-04'));
    // A bill and its payment: Nu. 10,000 owed, Nu. 9,800 paid from the bank, Nu. 200 tax deducted and held.
    $supplier = (string) Str::uuid7();
    Postings::post(Postings::request([Postings::line('5220', Side::Debit, 1_000_000), new PostingLine(AccountRef::mapping('payables.payable'), Side::Credit, Money::chhetrum(1_000_000), new PartyRef(PartyKind::Supplier, $supplier))], '2027-02-05'));
    Postings::post(Postings::request([
        new PostingLine(AccountRef::mapping('payables.payable'), Side::Debit, Money::chhetrum(1_000_000), new PartyRef(PartyKind::Supplier, $supplier)),
        Postings::line('1100', Side::Credit, 980_000),
        Postings::line('payables.tax_withheld', Side::Credit, 20_000),
    ], '2027-02-06'));

    $rows = cfRows('2027-02-01', '2027-02-28');
    expect(cfLines($rows))->toBe([__('ledger.cash_flow.fees_received'), __('ledger.cash_flow.paid_to_suppliers'), __('ledger.cash_flow.tax_withheld')])
        ->and(cfAmount($rows, __('ledger.cash_flow.fees_received')))->toBe('25,000')
        ->and(cfAmount($rows, __('ledger.cash_flow.paid_to_suppliers')))->toBe('-10,000')
        ->and(cfAmount($rows, __('ledger.cash_flow.tax_withheld')))->toBe('200')
        ->and(cfAmount($rows, __('ledger.cash_flow.operating_total')))->toBe('15,200')
        ->and(cfAmount($rows, __('ledger.cash_flow.difference')))->toBe('0');
});

it('a voided payment and its reversal net to nothing in the period', function (): void {
    cfBooks();
    cfOpening();
    $pema = (string) Str::uuid7();
    Postings::post(Postings::charge($pema, 3_000_000, '2027-02-01'));
    $payment = Postings::post(Postings::request([Postings::line('1100', Side::Debit, 2_000_000), Postings::line('fees.receivable', Side::Credit, 2_000_000, $pema)], '2027-02-03'));
    Postings::reverse($payment, '2027-02-04');

    $rows = cfRows('2027-02-01', '2027-02-28');
    expect(cfLines($rows))->toBe([])
        ->and(cfAmount($rows, __('ledger.cash_flow.net_change')))->toBe('0')
        ->and(cfAmount($rows, __('ledger.cash_flow.difference')))->toBe('0');

    // A reversal in a later month shows there, as money out.
    $later = Postings::post(Postings::request([Postings::line('1100', Side::Debit, 1_000_000), Postings::line('fees.receivable', Side::Credit, 1_000_000, $pema)], '2027-02-10'));
    Postings::reverse($later, '2027-03-02');
    expect(cfAmount(cfRows('2027-03-01', '2027-03-31'), __('ledger.cash_flow.fees_received')))->toBe('-10,000')
        ->and(cfAmount(cfRows('2027-03-01', '2027-03-31'), __('ledger.cash_flow.difference')))->toBe('0');
});

it('buying equipment from the bank is investing', function (): void {
    cfBooks();
    cfOpening();
    Postings::post(Postings::request([Postings::line('1510', Side::Debit, 4_500_000), Postings::line('1100', Side::Credit, 4_500_000)], '2027-02-15'));
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 10_000_000), Postings::line('3000', Side::Credit, 10_000_000)], '2027-02-16'));

    $rows = cfRows('2027-02-01', '2027-02-28');
    $investing = array_search(__('ledger.cash_flow.heading.investing'), array_column($rows, 1), true);
    $financing = array_search(__('ledger.cash_flow.heading.financing'), array_column($rows, 1), true);
    expect($investing)->toBeInt()
        ->and($rows[$investing + 1])->toBe(['line', 'Furniture and equipment', '-45,000'])
        ->and($rows[$investing + 2])->toBe(['total', __('ledger.cash_flow.investing_total'), '-45,000'])
        ->and($rows[$financing + 1])->toBe(['line', "Owner's capital", '100,000'])
        ->and(cfAmount($rows, __('ledger.cash_flow.operating_total')))->toBe('0')
        ->and(cfAmount($rows, __('ledger.cash_flow.net_change')))->toBe('55,000')
        ->and(cfAmount($rows, __('ledger.cash_flow.difference')))->toBe('0');
});

it('outstanding items at switch-over do not appear as operating cash', function (): void {
    cfBooks();
    app(SaveOpeningFigures::class)->handle([
        ['account_id' => LedgerChart::account('1100')->id, 'side' => Side::Debit, 'amount' => Money::ngultrum(100_000)],
        ['account_id' => LedgerChart::account('3100')->id, 'side' => Side::Credit, 'amount' => Money::ngultrum(100_000)],
    ]);
    $opening = app(PostOpeningJournal::class)->handle();
    // The statement said Nu. 104,500: a cheque of Nu. 5,000 not presented, a deposit of Nu. 500 not credited.
    $list = app(RecordOutstandingItems::class)->handle(LedgerChart::account('1100')->id, Money::ngultrum(104_500), [
        ['date' => CarbonImmutable::parse('2026-12-28'), 'reference' => 'CHQ-1001', 'description' => 'Cheque to a supplier', 'direction' => OutstandingDirection::Out, 'amount' => Money::ngultrum(5_000)],
        ['date' => CarbonImmutable::parse('2026-12-31'), 'reference' => 'DEP-9', 'description' => 'Fees banked on the last day', 'direction' => OutstandingDirection::In, 'amount' => Money::ngultrum(500)],
    ]);
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 1_200_000), Postings::line('4220', Side::Credit, 1_200_000)], '2027-01-10'));

    $rows = cfRows('2027-01-01', '2027-01-31');
    expect(cfLines($rows))->toBe(['Donations and grants'])
        ->and(cfAmount($rows, 'Opening balance equity'))->toBeFalse()
        ->and(cfAmount($rows, __('ledger.cash_flow.start')))->toBe('100,000')
        ->and(cfAmount($rows, __('ledger.cash_flow.net_change')))->toBe('12,000')
        ->and(cfAmount($rows, __('ledger.cash_flow.end')))->toBe('112,000')
        ->and(cfAmount($rows, __('ledger.cash_flow.difference')))->toBe('0');

    // Voided in February, after the items were recorded: their reversals are not operating cash either.
    Carbon::setTestNow('2027-02-03 10:00:00');
    app(VoidOutstandingItems::class)->handle($list, 'Typed against the wrong bank');
    expect(Journal::query()->where('kind', JournalKind::Reversal)->count())->toBeGreaterThan(0);
    $january = cfRows('2027-01-01', '2027-01-31');
    expect(cfLines($january))->toBe(['Donations and grants'])
        ->and(cfAmount($january, __('ledger.cash_flow.end')))->toBe('112,000')
        ->and(cfAmount($january, __('ledger.cash_flow.difference')))->toBe('0');

    // And the opening journal's reversal is not either.
    app(ReverseJournal::class)->handle($opening->id, 'Figures typed wrong');
    $all = cfRows('2027-01-01', '2027-02-28');
    expect(cfLines($all))->toBe(['Donations and grants'])
        ->and(cfAmount($all, __('ledger.cash_flow.start')))->toBe('0')
        ->and(cfAmount($all, __('ledger.cash_flow.end')))->toBe('12,000')
        ->and(cfAmount($all, __('ledger.cash_flow.difference')))->toBe('0');
});

it('shows the cash flow on the Reports page with its range', function (): void {
    cfBooks();
    cfOpening();

    expect(LedgerReport::STATEMENTS)->toContain(CashFlowStatement::KEY)
        ->and(LedgerReport::resolve(CashFlowStatement::KEY, []))->toBe(['from' => '2027-05-01', 'to' => '2027-05-10']);

    Livewire::test(Reports::class, ['report' => CashFlowStatement::KEY])
        ->assertSet('from', '2027-05-01')
        ->assertSet('to', '2027-05-10')
        ->assertSee(__('ledger.reports.cash_flow.title'))
        ->assertSee(__('ledger.cash_flow.heading.operating'))
        ->assertSee(__('ledger.cash_flow.difference'));
});

it('a year can be read across two financial years', function (): void {
    cfBooks();
    app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2028-01-01'));
    cfOpening();
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 100_000), Postings::line('4220', Side::Credit, 100_000)], '2027-12-31'));
    Carbon::setTestNow('2028-02-10 10:00:00');
    Postings::post(Postings::request([Postings::line('5010', Side::Debit, 50_000), Postings::line('1100', Side::Credit, 50_000)], '2028-01-02'));

    $rows = cfRows('2027-12-01', '2028-01-31');
    expect(cfAmount($rows, __('ledger.cash_flow.start')))->toBe('300,000')
        ->and(cfAmount($rows, __('ledger.cash_flow.net_change')))->toBe('500')
        ->and(cfAmount($rows, __('ledger.cash_flow.end')))->toBe('300,500')
        ->and(cfAmount($rows, __('ledger.cash_flow.difference')))->toBe('0');
});
