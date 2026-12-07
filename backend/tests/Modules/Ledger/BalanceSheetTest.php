<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Ledger\Actions\PostOpeningJournal;
use App\Modules\Ledger\Actions\RecordOutstandingItems;
use App\Modules\Ledger\Actions\SaveOpeningFigures;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Livewire\Reports;
use App\Modules\Ledger\OutstandingDirection;
use App\Modules\Ledger\Reports\BalanceSheet;
use App\Modules\Ledger\Reports\IncomeAndExpenditure;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Money\Money;
use App\Platform\Reporting\Actions\ExportReport;
use App\Platform\Reporting\PdfRenderer;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Navigation;
use App\Platform\Ui\NavItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\Postings;

/*
 * The balance sheet (design 8.1; plan G1; D47): assets, liabilities, and equity with the accumulated surplus worked out
 * (3100's posted opening balance plus every earlier financial year's income less expenditure) and the surplus for the
 * year to date; it ends with "Assets less liabilities and equity (must be nothing)", which always reads nothing.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2028-05-10 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** A school with its 2027 and 2028 books, switched over on 1 January 2027, its accountant signed in. */
function bsBooks(): School
{
    $school = School::factory()->create();
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    booksOf($school);
    ActsInSchool::signedIn($school, $accountant);
    app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2028-01-01'));

    return $school;
}

/**
 * An opening journal (kind opening) on 1 January 2027: the bank Nu. 300,000 and furniture Nu. 50,000, against owner's
 * capital Nu. 250,000 and the old books' surplus of Nu. 100,000 on 3100. Then 2027's income Nu. 900,000 and
 * expenditure Nu. 650,000, and 2028's (to 10 May) income Nu. 200,000 and expenditure Nu. 50,000, with a deposit held.
 */
function bsTwoYears(): void
{
    Postings::post(Postings::request([
        Postings::line('1100', Side::Debit, 30_000_000),
        Postings::line('1510', Side::Debit, 5_000_000),
        Postings::line('3000', Side::Credit, 25_000_000),
        Postings::line('3100', Side::Credit, 10_000_000),
    ], '2027-01-01', kind: PostingKind::Opening));
    $pema = (string) Str::uuid7();
    Postings::post(Postings::charge($pema, 85_000_000, '2027-03-01'));
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 80_000_000), Postings::line('fees.receivable', Side::Credit, 80_000_000, $pema)], '2027-06-01'));
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 5_000_000), Postings::line('4220', Side::Credit, 5_000_000)], '2027-07-01'));
    Postings::post(Postings::request([Postings::line('5010', Side::Debit, 65_000_000), Postings::line('1100', Side::Credit, 65_000_000)], '2027-12-31'));
    Postings::post(Postings::charge($pema, 20_000_000, '2028-02-01'));
    Postings::post(Postings::request([Postings::line('5220', Side::Debit, 5_000_000), Postings::line('1100', Side::Credit, 5_000_000)], '2028-03-01'));
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 1_000_000), Postings::line('2400', Side::Credit, 1_000_000)], '2028-04-01'));
}

/**
 * The balance sheet's rows as of $asOf as [row_kind, code, name, amount as text or null].
 *
 * @return list<array{string, string|null, string, string|null}>
 */
function bsRows(string $asOf): array
{
    $rows = app(ReportRegistry::class)->get(BalanceSheet::KEY)->rows(['as_of' => $asOf]);

    $text = [];
    foreach ($rows as $row) {
        $amount = $row['amount'] ?? null;
        $code = $row['code'] ?? null;
        $kind = $row['row_kind'] ?? null;
        $name = $row['name'] ?? null;
        if (! is_string($kind) || ! is_string($name)) {
            throw new RuntimeException('A row came back in another shape.');
        }
        $text[] = [$kind, is_string($code) ? $code : null, $name, $amount instanceof Money ? $amount->formatShort() : null];
    }

    return $text;
}

/**
 * The amount text of the last row of $rows: "Assets less liabilities and equity (must be nothing)".
 *
 * @param  list<array{string, string|null, string, string|null}>  $rows
 */
function bsLast(array $rows): ?string
{
    return $rows === [] ? throw new RuntimeException('No rows.') : $rows[count($rows) - 1][3];
}

/**
 * The amount of the last row of income and expenditure for $from to $to ("Surplus (deficit)") as text.
 */
function bsSurplus(string $from, string $to): string
{
    $rows = iterator_to_array(app(ReportRegistry::class)->get(IncomeAndExpenditure::KEY)->rows(['from' => $from, 'to' => $to]), false);
    $last = $rows === [] ? null : $rows[count($rows) - 1]['amount'] ?? null;

    return $last instanceof Money ? $last->formatShort() : throw new RuntimeException('No surplus.');
}

/**
 * The amount text of the row named $name in $rows.
 *
 * @param  list<array{string, string|null, string, string|null}>  $rows
 */
function bsAmount(array $rows, string $name): ?string
{
    foreach ($rows as $row) {
        if ($row[2] === $name) {
            return $row[3];
        }
    }

    throw new RuntimeException("No row named {$name}.");
}

it('the balance sheet balances with computed accumulated surplus', function (): void {
    bsBooks();
    bsTwoYears();

    expect(bsRows('2028-05-10'))->toBe([
        ['heading', null, __('ledger.statement.heading.asset'), null],
        ['heading', '1000', 'Cash and bank', null],
        ['line', '1100', 'Bank account 1', '460,000'],
        ['total', null, __('ledger.statement.group_total', ['name' => 'Cash and bank']), '460,000'],
        ['line', '1200', 'Fees receivable', '250,000'],
        ['heading', '1500', 'Fixed assets', null],
        ['line', '1510', 'Furniture and equipment', '50,000'],
        ['total', null, __('ledger.statement.group_total', ['name' => 'Fixed assets']), '50,000'],
        ['total', null, __('ledger.statement.total.asset'), '760,000'],
        ['heading', null, __('ledger.statement.heading.liability'), null],
        ['line', '2400', 'Refundable deposits held', '10,000'],
        ['total', null, __('ledger.statement.total.liability'), '10,000'],
        ['heading', null, __('ledger.statement.heading.equity'), null],
        ['line', '3000', 'Owner\'s capital', '250,000'],
        ['line', null, __('ledger.statement.accumulated_surplus'), '350,000'],
        ['line', null, __('ledger.statement.surplus_for_year'), '150,000'],
        ['total', null, __('ledger.statement.total.equity'), '750,000'],
        ['total', null, __('ledger.statement.must_be_nothing'), '0'],
    ]);

    // The surplus for the year to date is what income and expenditure says for the year to that day.
    expect(bsSurplus('2028-01-01', '2028-05-10'))->toBe('150,000');
});

it('prior-year surplus rolls into accumulated surplus', function (): void {
    bsBooks();
    bsTwoYears();

    // On the last day of 2027 the year's surplus (Nu. 250,000) is the year's; the next day it is accumulated.
    $december = bsRows('2027-12-31');
    $january = bsRows('2028-01-01');
    expect(bsAmount($december, __('ledger.statement.accumulated_surplus')))->toBe('100,000')
        ->and(bsAmount($december, __('ledger.statement.surplus_for_year')))->toBe('250,000')
        ->and(bsLast($december))->toBe('0')
        ->and(bsAmount($january, __('ledger.statement.accumulated_surplus')))->toBe('350,000')
        ->and(bsAmount($january, __('ledger.statement.surplus_for_year')))->toBe('0')
        ->and(bsLast($january))->toBe('0');

    // A day no financial year covers (after the last): the last year that began is still the year.
    expect(bsAmount(bsRows('2029-03-01'), __('ledger.statement.surplus_for_year')))->toBe('150,000');
    // Before the books began: nothing at all, and still balanced.
    $before = bsRows('2026-06-30');
    expect(bsAmount($before, __('ledger.statement.accumulated_surplus')))->toBe('0')
        ->and(bsLast($before))->toBe('0');
});

it('the opening surplus on 3100 is part of accumulated surplus', function (): void {
    bsBooks();
    // The old books' trial balance, typed and posted as the accountant does.
    app(SaveOpeningFigures::class)->handle([
        ['account_id' => LedgerChart::account('1100')->id, 'side' => Side::Debit, 'amount' => Money::ngultrum(120_000)],
        ['account_id' => LedgerChart::account('3000')->id, 'side' => Side::Credit, 'amount' => Money::ngultrum(45_000)],
        ['account_id' => LedgerChart::account('3100')->id, 'side' => Side::Credit, 'amount' => Money::ngultrum(75_000)],
    ]);
    app(PostOpeningJournal::class)->handle();

    $rows = bsRows('2027-01-31');
    expect(bsAmount($rows, __('ledger.statement.accumulated_surplus')))->toBe('75,000')
        ->and(bsAmount($rows, __('ledger.statement.surplus_for_year')))->toBe('0')
        ->and(bsAmount($rows, __('ledger.statement.total.equity')))->toBe('120,000')
        ->and(bsLast($rows))->toBe('0')
        ->and(array_column($rows, 1))->not->toContain('3100')
        ->and(array_column($rows, 1))->not->toContain('3900');
});

it('shows opening balance equity while the typed figures do not balance, and still balances', function (): void {
    bsBooks();
    app(SaveOpeningFigures::class)->handle([
        ['account_id' => LedgerChart::account('1100')->id, 'side' => Side::Debit, 'amount' => Money::ngultrum(100_000)],
        ['account_id' => LedgerChart::account('3100')->id, 'side' => Side::Credit, 'amount' => Money::ngultrum(90_000)],
    ]);
    app(PostOpeningJournal::class)->handle();

    $rows = bsRows('2027-01-31');
    expect(bsAmount($rows, 'Opening balance equity'))->toBe('10,000')
        ->and(bsAmount($rows, __('ledger.statement.accumulated_surplus')))->toBe('90,000')
        ->and(bsLast($rows))->toBe('0');
});

it('leaves the outstanding items at switch-over out of income and expenditure, and the balance sheet as the opening', function (): void {
    bsBooks();
    app(SaveOpeningFigures::class)->handle([
        ['account_id' => LedgerChart::account('1100')->id, 'side' => Side::Debit, 'amount' => Money::ngultrum(100_000)],
        ['account_id' => LedgerChart::account('3100')->id, 'side' => Side::Credit, 'amount' => Money::ngultrum(100_000)],
    ]);
    app(PostOpeningJournal::class)->handle();
    // The statement said Nu. 104,500: a cheque of Nu. 5,000 not presented, a deposit of Nu. 500 not credited.
    app(RecordOutstandingItems::class)->handle(LedgerChart::account('1100')->id, Money::ngultrum(104_500), [
        ['date' => CarbonImmutable::parse('2026-12-28'), 'reference' => 'CHQ-1001', 'description' => 'Cheque to a supplier', 'direction' => OutstandingDirection::Out, 'amount' => Money::ngultrum(5_000)],
        ['date' => CarbonImmutable::parse('2026-12-31'), 'reference' => 'DEP-9', 'description' => 'Fees banked on the last day', 'direction' => OutstandingDirection::In, 'amount' => Money::ngultrum(500)],
    ]);

    $rows = bsRows('2027-01-31');
    expect(bsAmount($rows, 'Bank account 1'))->toBe('100,000')
        ->and(bsAmount($rows, __('ledger.statement.accumulated_surplus')))->toBe('100,000')
        ->and(array_column($rows, 1))->not->toContain('3900')
        ->and(bsLast($rows))->toBe('0');

    $ie = iterator_to_array(app(ReportRegistry::class)->get(IncomeAndExpenditure::KEY)->rows(['from' => '2027-01-01', 'to' => '2027-01-31']), false);
    expect($ie)->toHaveCount(1)
        ->and($ie[0]['name'] ?? null)->toBe(__('ledger.statement.surplus'))
        ->and(bsSurplus('2027-01-01', '2027-01-31'))->toBe('0');
});

it('shows the statements on the Reports page to whoever reads the books, never to a facilitator', function (): void {
    Carbon::setTestNow('2026-12-20 10:00:00');
    [$school] = twoSchools();
    feesBooksOf($school);
    $pema = (string) Str::uuid7();
    Postings::post(Postings::charge($pema, 1_400_000, '2026-11-05'));
    Postings::post(Postings::request([Postings::line('5220', Side::Debit, 250_000), Postings::line('1100', Side::Credit, 250_000)], '2026-11-20'));

    Livewire::withQueryParams(['report' => BalanceSheet::KEY, 'as_of' => '2026-12-20'])->test(Reports::class)
        ->assertOk()
        ->assertSet('as_of', '2026-12-20')
        ->assertSeeInOrder([__('ledger.statement.heading.asset'), 'Fees receivable', __('ledger.statement.surplus_for_year'), 'Nu. 11,500.00', __('ledger.statement.must_be_nothing')]);
    Livewire::withQueryParams(['report' => IncomeAndExpenditure::KEY, 'from' => '2026-11-01', 'to' => '2026-11-30', 'compare' => 'previous_period'])->test(Reports::class)
        ->assertOk()
        ->assertSet('compare', 'previous_period')
        ->assertSeeInOrder(['Tuition fees', 'Nu. 14,000.00', __('ledger.statement.total.expense'), __('ledger.statement.surplus'), 'Nu. 11,500.00']);
    // The screen exports what it shows.
    Livewire::withQueryParams(['report' => BalanceSheet::KEY, 'as_of' => '2026-12-20'])->test(Reports::class)
        ->assertSee(__('ui.export.xlsx'))->call('export', 'xlsx')->assertOk()->call('export', 'pdf')->assertOk();
    // A compare the screen does not offer is none; a date it cannot read is today's.
    Livewire::withQueryParams(['report' => IncomeAndExpenditure::KEY, 'compare' => 'sideways', 'to' => '2026-13-45'])->test(Reports::class)
        ->assertSet('compare', 'none')->assertSet('to', '2026-12-20')->assertSet('from', '2026-12-01');
    ActsInSchool::none();

    $facilitator = ActsInSchool::userWithRole($school, Role::Facilitator);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    $support = ActsInSchool::userWithRole($school, Role::Support);
    http()->actingAs($facilitator, 'web')->get("/s/{$school->slug}/books/reports")->assertForbidden();
    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/books/reports")->assertOk()->assertSee(__('ledger.reports.balance_sheet.title'));
    http()->actingAs($support, 'web')->get("/s/{$school->slug}/books/reports?report=ledger.balance_sheet")->assertOk()->assertSee(__('ledger.statement.must_be_nothing'));
    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/books/reports?report=ledger.nothing")->assertNotFound();

    // The nav gives the page to whoever reads the books.
    $routes = inSchool($school, fn (): array => array_map(fn (NavItem $item): string => $item->route, app(Navigation::class)->for(app(SchoolAccess::class)->resolve($principal, $school))));
    expect($routes)->toContain('ledger.reports');
});

it('prints a statement as a PDF with its headings and totals marked', function (): void {
    bsBooks();
    bsTwoYears();

    $report = app(ReportRegistry::class)->get(BalanceSheet::KEY);
    $bytes = app(ExportReport::class)->now($report, ['as_of' => '2028-05-10'], ReportFormat::Pdf);

    expect(substr($bytes, 0, 4))->toBe('%PDF');

    // The PDF's table marks a heading and a total row by their kind; a report without kinds prints plain rows.
    $html = app(PdfRenderer::class)->html('reporting::pdf.table', [
        'title' => 'A statement',
        'period' => 'May 2028',
        'headers' => [['Account', false], ['Amount', true]],
        'rows' => [[['Assets', false], ['', false]], [['Bank', false], ['Nu. 1.00', true]], [['Total assets', false], ['Nu. 1.00', true]]],
        'kinds' => ['heading', 'line', 'total'],
    ]);
    expect($html)->toContain('<tr class="heading">')->toContain('<tr class="line">')->toContain('<tr class="total">');
    $plain = app(PdfRenderer::class)->html('reporting::pdf.table', ['title' => 'A list', 'period' => 'May 2028', 'headers' => [['Name', false]], 'rows' => [[['Pema', false]]]]);
    expect($plain)->not->toContain('<tr class=');
});
