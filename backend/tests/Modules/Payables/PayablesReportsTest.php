<?php

declare(strict_types=1);

use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Payables\Actions\RecordOpeningBill;
use App\Modules\Payables\Actions\SaveSupplier;
use App\Modules\Payables\Actions\SubmitBill;
use App\Modules\Payables\Actions\VoidBill;
use App\Modules\Payables\Actions\VoidPettyCashVoucher;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Livewire\Reports as ReportsScreen;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\Posting\BillApproved;
use App\Modules\Payables\Queries\BillReads;
use App\Modules\Payables\Queries\PayablesReportReads;
use App\Modules\Payables\Reports\PayablesReport;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Reporting\Actions\ExportReport;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;
use Tests\Support\LedgerChart;
use Tests\Support\PettyCash;

/*
 * The payables reports (design 8.1; plan E5): each a Report for payables.report.view, on screen at /payables/reports and
 * exported to Excel and PDF; those that tie to the books print the books' figure and the difference.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * The books switched over on 1 November 2026, Payables on, the accountant signed in. Druk Stationers (bank details
 * kept): bill INV-1, Nu. 4,500 of stationery dated and due 10 November, Nu. 2,000 of it paid; INV-3, Nu. 3,000, voided by
 * the principal. Norbu Traders (30 days): INV-2 of 12 November, Nu. 3,000 of stationery and Nu. 5,000 of repairs, due
 * 12 December; an opening bill of Nu. 6,000 due 1 October; INV-4, Nu. 2,000 of activities due 18 November. The float
 * (1020) funded Nu. 5,000 on 2 November, a voucher of Nu. 500 on 5 November and one of Nu. 300 on 6 November, voided.
 *
 * @return array{school: School, accountant: User, druk: Supplier, norbu: Supplier, voided: Bill}
 */
function prSchool(): array
{
    [$school, $accountant] = Bills::books();
    $druk = app(SaveSupplier::class)->handle(null, ['name' => 'Druk Stationers', 'payment_terms_days' => 0, 'bank_name' => 'Bank of Bhutan', 'bank_account_no' => '200123456789']);
    $norbu = Bills::supplier('Norbu Traders', 30);

    $one = Bills::submitted($druk, 4_500, 'INV-1', '2026-11-10');
    app(SubmitBill::class)->handle(Bills::draft($norbu, [Bills::line('5120', 3_000), Bills::line('5230', 5_000, 'Door repairs')], '2026-11-12', 'INV-2'));
    $voided = Bills::submitted($druk, 3_000, 'INV-3', '2026-11-11');
    app(RecordOpeningBill::class)->handle($norbu->id, 'OB-1', CarbonImmutable::parse('2026-09-01'), CarbonImmutable::parse('2026-10-01'), Money::ngultrum(6_000), 'Owed at the switch-over', (string) Str::uuid7());
    app(SubmitBill::class)->handle(Bills::draft($norbu, [Bills::line('5130', 2_000, 'Sports day')], '2026-11-15', 'INV-4', dueOn: '2026-11-18'));
    Bills::pay($druk, [$one->id => 2_000]);

    PettyCash::fund(5_000);
    PettyCash::spend(500, '2026-11-05');
    $spoilt = PettyCash::spend(300, '2026-11-06', payee: 'Tashi Store');
    app(VoidPettyCashVoucher::class)->handle($spoilt, 'Written twice');

    Bills::principal($school);
    app(VoidBill::class)->handle($voided, 'Entered twice');
    ActsInSchool::signedIn($school, $accountant);

    return ['school' => $school, 'accountant' => $accountant, 'druk' => $druk, 'norbu' => $norbu, 'voided' => $voided->refresh()];
}

/**
 * The report's rows for $params, as the export reads them.
 *
 * @param  array<string, mixed>  $params
 * @return list<array<string, mixed>>
 */
function prRows(string $key, array $params = []): array
{
    return array_values([...app(ReportRegistry::class)->get($key)->rows($params)]);
}

/**
 * The row whose $column is $name.
 *
 * @param  list<array<string, mixed>>  $rows
 * @return array<string, mixed>
 */
function prRow(array $rows, string $name, string $column = 'name'): array
{
    foreach ($rows as $row) {
        if (($row[$column] ?? null) === $name) {
            return $row;
        }
    }

    throw new LogicException("No row named [{$name}].");
}

function prCell(mixed $value): string
{
    return $value instanceof Money ? $value->format() : (is_scalar($value) ? (string) $value : '');
}

/**
 * @param  list<array<string, mixed>>  $rows
 * @return list<string>
 */
function prNames(array $rows, string $column = 'name'): array
{
    return array_map(fn (array $row): string => prCell($row[$column] ?? null), $rows);
}

it('owed by supplier equals accounts payable', function (): void {
    prSchool();
    $rows = prRows(PayablesReport::OWED_BY_SUPPLIER);
    $payable = Money::sum(app(PartyBalances::class)->balances(BillApproved::PAYABLE, PartyKind::Supplier));

    // Druk: 4,500 less 2,000 paid (the voided bill owes nothing); Norbu: 8,000, the opening 6,000 and 2,000.
    expect(prCell(prRow($rows, 'Druk Stationers')['owed']))->toBe('Nu. 2,500.00')
        ->and(prRow($rows, 'Druk Stationers')['bills'])->toBe(1)
        ->and(prCell(prRow($rows, 'Norbu Traders')['owed']))->toBe('Nu. 16,000.00')
        ->and(prCell(prRow($rows, __('payables.reports.total'))['owed']))->toBe('Nu. 18,500.00')
        ->and($payable->format())->toBe('Nu. 18,500.00')
        ->and(prCell(prRow($rows, __('payables.reports.books_payable'))['owed']))->toBe($payable->format())
        ->and(prCell(prRow($rows, __('payables.reports.difference'))['owed']))->toBe('Nu. 0.00')
        ->and(prNames($rows))->toBe(['Druk Stationers', 'Norbu Traders', __('payables.reports.total'), __('payables.reports.books_payable'), __('payables.reports.difference')]);
});

it('ages what is owed by supplier, the opening bill by its due day, and ties to accounts payable', function (): void {
    prSchool();
    $rows = prRows(PayablesReport::AGEING);
    $norbu = prRow($rows, 'Norbu Traders');
    $druk = prRow($rows, 'Druk Stationers');

    // On 15 November: INV-1 five days late; INV-2 and INV-4 not due; the opening bill 45 days late.
    expect(array_map(prCell(...), array_intersect_key($norbu, array_flip(['not_due', '1_30', '31_60', '61_90', 'over_90', 'owed']))))
        ->toBe(['not_due' => 'Nu. 10,000.00', '1_30' => 'Nu. 0.00', '31_60' => 'Nu. 6,000.00', '61_90' => 'Nu. 0.00', 'over_90' => 'Nu. 0.00', 'owed' => 'Nu. 16,000.00'])
        ->and(prCell($druk['1_30']))->toBe('Nu. 2,500.00')
        ->and(prCell(prRow($rows, __('payables.reports.total'))['owed']))->toBe('Nu. 18,500.00')
        ->and(prCell(prRow($rows, __('payables.reports.difference'))['owed']))->toBe('Nu. 0.00');
});

it('lists what falls due this week, the overdue first, each linking to its bill', function (): void {
    prSchool();
    $rows = prRows(PayablesReport::DUE_THIS_WEEK);

    expect(prNames($rows, 'number'))->toBe(['OB-1', 'INV-1', 'INV-4', ''])
        ->and(prCell($rows[0]['owed']))->toBe('Nu. 6,000.00')->and($rows[0]['overdue'])->toBeTrue()
        ->and(prCell($rows[1]['owed']))->toBe('Nu. 2,500.00')
        ->and($rows[2]['overdue'])->toBeFalse()
        ->and(prCell($rows[3]['owed']))->toBe('Nu. 10,500.00')
        ->and(Bill::query()->whereKey($rows[1]['bill_id'])->value('supplier_bill_no'))->toBe('INV-1');
});

it('names a bill with no supplier\'s number so its row still opens it (review m3)', function (): void {
    ['school' => $school, 'norbu' => $norbu] = prSchool();
    $plain = app(SubmitBill::class)->handle(Bills::draft($norbu, [Bills::line('5130', 1_000, 'Chalk')], '2026-11-14', null, dueOn: '2026-11-16'));
    $row = prRow(prRows(PayablesReport::DUE_THIS_WEEK), $plain->id, 'bill_id');

    expect($row['number'])->toBe(__('payables.reports.no_number'));
    ActsInSchool::none();
    ActsInSchool::asSupport($school);
    Livewire::withQueryParams(['report' => PayablesReport::DUE_THIS_WEEK])->test(ReportsScreen::class)
        ->assertSeeHtml('<a href="'.route('payables.bills.show', ['school' => $school, 'bill' => $plain->id]).'">'.__('payables.reports.no_number').'</a>');
});

it('reads only the bills still owing for what is owed, never one paid in full (review m5)', function (): void {
    ['druk' => $druk] = prSchool();
    $paid = Bills::submitted($druk, 1_500, 'INV-PAID', '2026-11-12');
    Bills::pay($druk, [$paid->id => 1_500], reference: 'FT-2002');

    $owing = BillReads::stillOwing(Bill::query()->where('status', BillStatus::Approved))->orderBy('supplier_bill_no')->pluck('supplier_bill_no')->all();
    expect($owing)->toBe(['INV-1', 'INV-2', 'INV-4', 'OB-1'])
        ->and(array_map(fn (array $row): ?string => $row['bill']->supplier_bill_no, app(PayablesReportReads::class)->owing()))->not->toContain('INV-PAID')
        ->and(prCell(prRow(prRows(PayablesReport::OWED_BY_SUPPLIER), 'Druk Stationers')['owed']))->toBe('Nu. 2,500.00');
});

it('expenses by account equal the expense accounts\' debits from bills', function (): void {
    prSchool();
    $from = CarbonImmutable::parse('2026-11-01');
    $to = CarbonImmutable::parse('2026-11-30');
    $rows = prRows(PayablesReport::EXPENSES_BY_ACCOUNT, ['from' => '2026-11-01', 'to' => '2026-11-30']);
    $totals = app(AccountTotals::class);

    // Stationery: INV-1 4,500, INV-2 3,000 and the voided INV-3 3,000, voided back the same day; the opening bill is no
    // expense (it debits opening equity), so no row names 3900.
    $stationery = LedgerChart::account('5120');
    expect(prCell(prRow($rows, $stationery->code.' '.$stationery->name)['charged']))->toBe('Nu. 10,500.00')
        ->and(prCell(prRow($rows, $stationery->code.' '.$stationery->name)['voided']))->toBe('Nu. 3,000.00')
        ->and(prCell(prRow($rows, $stationery->code.' '.$stationery->name)['net']))->toBe('Nu. 7,500.00')
        ->and(array_filter(prNames($rows), fn (string $name): bool => str_starts_with($name, '3900')))->toBe([]);
    foreach (['5120', '5230', '5130'] as $code) {
        $account = LedgerChart::account($code);
        $row = prRow($rows, $account->code.' '.$account->name);
        expect(prCell($row['charged']))->toBe($totals->debitsByAccount([$account->id], $from, $to, [BillApproved::SOURCE_TYPE])[$account->id]->format())
            ->and(prCell($row['books']))->toBe(prCell($row['charged']))
            ->and(prCell($row['difference']))->toBe('Nu. 0.00');
    }
    expect(prCell(prRow($rows, __('payables.reports.total'))['charged']))->toBe('Nu. 17,500.00')
        ->and(prCell(prRow($rows, __('payables.reports.total'))['net']))->toBe('Nu. 14,500.00')
        // The total ties too: every account's bill debits, read at once (review m4).
        ->and(prCell(prRow($rows, __('payables.reports.total'))['books']))->toBe('Nu. 17,500.00')
        ->and(prCell(prRow($rows, __('payables.reports.total'))['difference']))->toBe('Nu. 0.00')
        // October holds none of them.
        ->and(prRows(PayablesReport::EXPENSES_BY_ACCOUNT, ['from' => '2026-10-01', 'to' => '2026-10-31']))->toHaveCount(1);
});

it('expenses by supplier leave the opening bill out and net off the voided one', function (): void {
    prSchool();
    $rows = prRows(PayablesReport::EXPENSES_BY_SUPPLIER, ['from' => '2026-11-01', 'to' => '2026-11-30']);

    expect(prCell(prRow($rows, 'Druk Stationers')['charged']))->toBe('Nu. 7,500.00')
        ->and(prCell(prRow($rows, 'Druk Stationers')['voided']))->toBe('Nu. 3,000.00')
        ->and(prCell(prRow($rows, 'Druk Stationers')['net']))->toBe('Nu. 4,500.00')
        ->and(prCell(prRow($rows, 'Norbu Traders')['net']))->toBe('Nu. 10,000.00')
        ->and(prCell(prRow($rows, __('payables.reports.total'))['net']))->toBe('Nu. 14,500.00');
});

it('the petty cash book ends at the float\'s ledger balance', function (): void {
    prSchool();
    $rows = prRows(PayablesReport::PETTY_CASH_BOOK, ['account' => PettyCash::account(), 'from' => '2026-11-01', 'to' => '2026-11-15']);
    $closing = prRow($rows, __('payables.reports.petty_cash.closing'), 'payee');

    expect(prCell($rows[0]['balance']))->toBe('Nu. 0.00')
        ->and(prCell($closing['balance']))->toBe(PettyCash::balance('2026-11-15')->format())
        ->and(prCell($closing['balance']))->toBe('Nu. 4,500.00')
        ->and(prCell(prRow($rows, __('payables.reports.difference'), 'payee')['balance']))->toBe('Nu. 0.00');
    // The voided voucher is marked (struck through on screen), and its money back on a row of its own.
    $spoilt = prRow($rows, 'Tashi Store', 'payee');
    expect($spoilt['voided'])->toBeTrue()->and(prCell($spoilt['out']))->toBe('Nu. 300.00')
        ->and(prRow($rows, 'Norbu Traders', 'payee')['voided'])->toBeFalse()
        ->and(prRow($rows, __('payables.petty_cash.void_back', ['payee' => 'Tashi Store']), 'payee')['in'])->toEqual(Money::ngultrum(300));

    // An account that is no float is refused: the first float is read instead.
    expect(prRows(PayablesReport::PETTY_CASH_BOOK, ['account' => LedgerChart::account('1100')->id, 'from' => '2026-11-01', 'to' => '2026-11-15']))->toEqual($rows);
});

it('every payables report exports to Excel and PDF, audited, and none shows a supplier\'s bank details', function (): void {
    prSchool();
    $before = AuditEvent::query()->where('action', ExportReport::AUDIT_ACTION)->count();
    $registry = app(ReportRegistry::class);

    foreach (PayablesReport::KEYS as $key) {
        $report = $registry->get($key);
        foreach (ReportFormat::cases() as $format) {
            expect(strlen(app(ExportReport::class)->now($report, [], $format)))->toBeGreaterThan(100);
        }
        expect($report->permission())->toBe('payables.report.view')
            ->and(array_filter(array_map(fn (Column $column): string => $column->key, $report->columns()), fn (string $column): bool => str_contains($column, 'bank')))->toBe([]);
        foreach (prRows($key, ['from' => '2026-11-01', 'to' => '2026-11-30']) as $row) {
            foreach ($row as $cell) {
                expect(str_contains(prCell($cell), '6789') || str_contains(prCell($cell), 'Bank of Bhutan'))->toBeFalse();
            }
        }
    }

    expect(AuditEvent::query()->where('action', ExportReport::AUDIT_ACTION)->count() - $before)->toBe(count(PayablesReport::KEYS) * 2);
});

it('shows the reports to whoever may see them, read only, and refuses a facilitator', function (): void {
    ['school' => $school, 'voided' => $voided] = prSchool();
    $facilitator = ActsInSchool::userWithRole($school, Role::Facilitator);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    ActsInSchool::none();

    http()->actingAs($facilitator, 'web')->get("/s/{$school->slug}/payables/reports")->assertForbidden();
    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/payables/reports")->assertOk()->assertSee(__('payables.reports.title'));
    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/payables/reports?report=payables.nothing")->assertNotFound();

    ActsInSchool::signedIn($school, $facilitator);
    Livewire::test(ReportsScreen::class)->assertForbidden();

    ActsInSchool::none();
    ActsInSchool::asSupport($school);
    Livewire::withQueryParams(['report' => PayablesReport::OWED_BY_SUPPLIER])->test(ReportsScreen::class)->assertOk()
        ->assertSee('Nu. 18,500.00')->assertSee(__('ui.export.xlsx'))
        ->call('export', 'pdf')->assertOk();
    // A bill's row links to its page; the petty cash book strikes a voided voucher through.
    Livewire::withQueryParams(['report' => PayablesReport::DUE_THIS_WEEK])->test(ReportsScreen::class)
        ->assertSee(route('payables.bills.show', ['school' => $school, 'bill' => Bill::query()->where('supplier_bill_no', 'INV-1')->value('id')]));
    Livewire::withQueryParams(['report' => PayablesReport::EXPENSES_BY_SUPPLIER, 'from' => '2026-11-01', 'to' => '2026-11-30'])->test(ReportsScreen::class)
        ->assertSee('Nu. 4,500.00');
    Livewire::withQueryParams(['report' => PayablesReport::PETTY_CASH_BOOK, 'from' => '2026-11-01', 'to' => '2026-11-15'])->test(ReportsScreen::class)
        ->assertSee('Tashi Store')->assertSeeHtml('line-through');
    expect($voided->status->value)->toBe('void');
});

it('reads a report\'s dates as calendar days, as the fee reports do: today\'s date is today, a day that is no day is the default (phase E fix wave)', function (): void {
    Bills::books();

    // Today in Thimphu is 15 November 2026: a range from today ends today and is the one day.
    [$from, $to] = PayablesReport::range(['from' => '2026-11-15']);
    expect([$from->toIso8601String(), $to->toIso8601String()])->toBe(['2026-11-15T00:00:00+00:00', '2026-11-15T00:00:00+00:00'])
        ->and(PayablesReport::rangeText($from, $to))->toBe('15 Nov 2026')
        // By default this month to today; a date that is no day, or not a date, is the default.
        ->and(array_map(fn (CarbonImmutable $day): string => $day->toIso8601String(), PayablesReport::range(['from' => '2026-02-30', 'to' => 'soon'])))
        ->toBe(['2026-11-01T00:00:00+00:00', '2026-11-15T00:00:00+00:00']);
});
