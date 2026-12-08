<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\MatchByHand;
use App\Modules\Banking\Actions\RunMatcher;
use App\Modules\Banking\Livewire\Reports as ReportsScreen;
use App\Modules\Banking\Reports\BankingReport;
use App\Modules\Banking\Support\BankingHomeCard;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Reporting\Actions\ExportReport;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\BankMatches;
use Tests\Support\BankStatements;
use Tests\Support\LedgerChart;

/*
 * The banking reports (design 8.1; plan F4, D52): the reconciliation statement of a bank as of a day (the books'
 * balance, less and add each item not yet on the statement, the statement's balance, the difference) and the items
 * not yet matched on either side; and the accountant's home card (unmatched bank lines, proposals to confirm).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-05 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * November on the bank 1100, as ReconciliationTest's: 250,000 banked and matched, a cheque of 6,000 and a receipt of
 * 14,000 not on the statement, which closes at 250,000. Plus a December line of 900 the books do not have.
 */
function brSchool(): School
{
    [$school] = Banking::books();
    $deposit = Banking::transfer('1010', '1100', 250_000, on: '2026-11-02');
    Banking::transfer('1100', '1010', 6_000, on: '2026-11-27', description: 'Cheque 1002');
    Banking::transfer('1010', '1100', 14_000, on: '2026-11-29', description: 'Fees banked');
    [, [$line]] = BankMatches::statement('2026-11-01', '2026-11-30', 250_000, [[250_000, 0, '2026-11-03']]);
    app(MatchByHand::class)->handle($line, [BankMatches::ledgerLine($deposit->id)->id => Money::ngultrum(250_000)]);
    BankMatches::statement('2026-12-01', '2026-12-04', 250_900, [[900, 0, '2026-12-03', 'INT-12']], opening: 250_000);

    return $school;
}

/**
 * @param  array<string, mixed>  $params
 * @return list<array<string, mixed>>
 */
function brRows(string $key, array $params): array
{
    return array_values([...app(ReportRegistry::class)->get($key)->rows($params)]);
}

/** @param array<string, mixed> $row */
function brCell(array $row, string $column): string
{
    $cell = $row[$column] ?? null;

    return $cell instanceof Money ? $cell->formatPlain() : (string) (is_scalar($cell) ? $cell : '');
}

it('the reconciliation statement lists each uncleared item and ends at the statement balance', function (): void {
    brSchool();
    $rows = brRows(BankingReport::RECONCILIATION_STATEMENT, ['account' => LedgerChart::account('1100')->id, 'as_of' => '2026-11-30']);

    expect(array_map(fn (array $row): array => [brCell($row, 'item'), brCell($row, 'reference'), brCell($row, 'amount')], $rows))->toBe([
        [__('banking.reports.statement.books_balance'), '', '258000.00'],
        [__('banking.reports.statement.less_receipts'), '', ''],
        ['Fees banked', $rows[2]['reference'], '14000.00'],
        [__('banking.reports.statement.add_payments'), '', ''],
        ['Cheque 1002', $rows[4]['reference'], '6000.00'],
        [__('banking.reports.statement.books_adjusted'), '', '250000.00'],
        [__('banking.reports.statement.statement_balance'), '', '250000.00'],
        [__('banking.reports.statement.difference'), '', '0.00'],
    ])->and(brCell($rows[2], 'date'))->toBe('29 Nov 2026');

    // As of 4 Dec the interest is on the statement but not in the books: the statement's side lists it.
    $december = brRows(BankingReport::RECONCILIATION_STATEMENT, ['account' => LedgerChart::account('1100')->id, 'as_of' => '2026-12-04']);
    expect(array_map(fn (array $row): string => brCell($row, 'item'), array_slice($december, -5)))->toBe([
        __('banking.reports.statement.statement_balance'),
        __('banking.reports.statement.less_statement_in'),
        'Deposit',
        __('banking.reports.statement.statement_adjusted'),
        __('banking.reports.statement.difference'),
    ])->and(brCell($december[count($december) - 1], 'amount'))->toBe('0.00');
});

it('says no statement covers a day inside a gap between statements, with no difference (Phase F review m4)', function (): void {
    brSchool();
    Carbon::setTestNow('2026-12-25 10:00:00');
    // A statement from 10 Dec: 5 to 9 Dec are covered by none, so the bank's balance those days is not known.
    BankMatches::statement('2026-12-10', '2026-12-12', 250_900, [], opening: 250_900);
    $gap = brRows(BankingReport::RECONCILIATION_STATEMENT, ['account' => LedgerChart::account('1100')->id, 'as_of' => '2026-12-07']);
    $last = $gap[count($gap) - 1];

    $items = array_map(fn (array $row): string => brCell($row, 'item'), $gap);
    expect($items)->toContain(__('banking.reports.statement.no_statement'))
        ->and(in_array(__('banking.reports.statement.statement_balance'), $items, true))->toBeFalse()
        ->and(brCell($last, 'item'))->toBe(__('banking.reports.statement.difference'))
        ->and(brCell($last, 'amount'))->toBe('');

    // A day a statement covers, and a day after the last one, still show the balance.
    foreach (['2026-12-11', '2026-12-20'] as $day) {
        $rows = brRows(BankingReport::RECONCILIATION_STATEMENT, ['account' => LedgerChart::account('1100')->id, 'as_of' => $day]);
        expect(array_map(fn (array $row): string => brCell($row, 'item'), $rows))->toContain(__('banking.reports.statement.statement_balance'));
    }
});

it('the unmatched items report lists the statement lines not in the books and the entries not on the statement', function (): void {
    brSchool();
    $rows = brRows(BankingReport::UNMATCHED_ITEMS, ['account' => LedgerChart::account('1100')->id, 'as_of' => '2026-12-04']);

    expect(array_map(fn (array $row): array => [brCell($row, 'side'), brCell($row, 'description'), brCell($row, 'money_in'), brCell($row, 'money_out')], $rows))->toBe([
        [__('banking.reports.side.statement'), 'Deposit', '900.00', ''],
        [__('banking.reports.side.books'), 'Cheque 1002', '', '6000.00'],
        [__('banking.reports.side.books'), 'Fees banked', '14000.00', ''],
    ]);
});

it('reads a bad account or day as the defaults, and exports every banking report, audited', function (): void {
    brSchool();
    $before = AuditEvent::query()->where('action', ExportReport::AUDIT_ACTION)->count();
    $registry = app(ReportRegistry::class);

    expect(brRows(BankingReport::RECONCILIATION_STATEMENT, ['account' => LedgerChart::account('1010')->id, 'as_of' => 'not a day']))
        ->toEqual(brRows(BankingReport::RECONCILIATION_STATEMENT, ['account' => LedgerChart::account('1100')->id, 'as_of' => '2026-12-05']));
    foreach (BankingReport::KEYS as $key) {
        $report = $registry->get($key);
        expect($report->permission())->toBe('banking.report.view');
        foreach (ReportFormat::cases() as $format) {
            expect(strlen(app(ExportReport::class)->now($report, ['as_of' => '2026-11-30'], $format)))->toBeGreaterThan(100);
        }
    }

    expect(AuditEvent::query()->where('action', ExportReport::AUDIT_ACTION)->count() - $before)->toBe(count(BankingReport::KEYS) * 2);
});

it('shows the reports to whoever sees the books and refuses a facilitator', function (): void {
    $school = brSchool();
    $facilitator = ActsInSchool::userWithRole($school, Role::Facilitator);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    ActsInSchool::none();

    http()->actingAs($facilitator, 'web')->get("/s/{$school->slug}/banking/reports")->assertForbidden();
    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/banking/reports")->assertOk()->assertSee(__('banking.reports.title'));
    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/banking/reports?report=banking.nothing")->assertNotFound();

    ActsInSchool::asSupport($school);
    Livewire::withQueryParams(['report' => BankingReport::RECONCILIATION_STATEMENT, 'as_of' => '2026-11-30'])->test(ReportsScreen::class)->assertOk()
        ->assertSee('Nu. 258,000.00')->assertSee('Fees banked')->assertSee(__('ui.export.xlsx'))
        ->call('export', 'pdf')->assertOk();
});

it('the home card counts the unmatched bank lines and the proposals to confirm', function (): void {
    brSchool();
    // The cheque's line arrives a day later: the matcher proposes it (same amount, no reference).
    BankMatches::line(0, 6_000, date: '2026-11-28');
    app(RunMatcher::class)->handle(BankStatements::bank());
    $card = app(BankingHomeCard::class);

    expect($card->permission())->toBe('banking.reconcile')
        ->and(array_map(fn (array $item): array => [$item['label'], $item['count']], $card->items(AccessContext::current() ?? throw new LogicException('Signed in.'))))->toBe([
            [__('banking.home.unmatched'), 1],
            [__('banking.home.proposed'), 1],
        ]);
});
