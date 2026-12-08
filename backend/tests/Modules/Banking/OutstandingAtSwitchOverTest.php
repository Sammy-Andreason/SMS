<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\CompleteReconciliation;
use App\Modules\Banking\Actions\MatchByHand;
use App\Modules\Banking\Actions\SetLineAside;
use App\Modules\Banking\Actions\VoidMatch;
use App\Modules\Banking\Livewire\Reconcile\Account;
use App\Modules\Banking\MatchMethod;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Queries\MatchReads;
use App\Modules\Banking\Queries\ReconciliationReads;
use App\Modules\Banking\Support\StatementPeriod;
use App\Modules\Ledger\Actions\PostOpeningJournal;
use App\Modules\Ledger\Actions\RecordOutstandingItems;
use App\Modules\Ledger\Actions\SaveOpeningFigures;
use App\Modules\Ledger\Actions\VoidOutstandingItems;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Models\OutstandingItem;
use App\Modules\Ledger\Models\OutstandingList;
use App\Modules\Ledger\OutstandingDirection;
use App\Modules\Ledger\Queries\OpeningReads;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\BankMatches;
use Tests\Support\BankStatements;
use Tests\Support\LedgerChart;

/*
 * A cheque and a deposit outstanding in the old books at switch-over (Phase F review I-3). The books open the bank at
 * Nu. 100,000 (1 Nov 2026); the bank's statement says 104,500, because cheque CHQ-1001 of 5,000 is not yet presented
 * and a deposit of 500 not yet credited. With the list recorded, each item is a money line: the cheque presents in
 * November and the matcher takes it by its number, the deposit is credited and matched by hand, and November completes
 * with no difference. Before, the first reconciliation could never complete.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-05 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** The books opened with the bank at Nu. 100,000 and the list of what was outstanding recorded. */
function oasOpen(): OutstandingList
{
    Banking::books();
    app(SaveOpeningFigures::class)->handle([
        ['account_id' => LedgerChart::account('1100')->id, 'side' => Side::Debit, 'amount' => Money::ngultrum(100_000)],
        ['account_id' => LedgerChart::account('3100')->id, 'side' => Side::Credit, 'amount' => Money::ngultrum(100_000)],
    ]);
    app(PostOpeningJournal::class)->handle();

    return app(RecordOutstandingItems::class)->handle(LedgerChart::account('1100')->id, Money::ngultrum(104_500), [
        ['date' => CarbonImmutable::parse('2026-10-28'), 'reference' => 'CHQ-1001', 'description' => 'Cheque to a supplier', 'direction' => OutstandingDirection::Out, 'amount' => Money::ngultrum(5_000)],
        ['date' => CarbonImmutable::parse('2026-10-31'), 'reference' => null, 'description' => 'Fees banked on the last day', 'direction' => OutstandingDirection::In, 'amount' => Money::ngultrum(500)],
    ]);
}

/**
 * November's statement: opening 104,500, the deposit credited on 12 Nov (no reference), the cheque presented on
 * 20 Nov, closing 100,000.
 *
 * @return list<BankStatementLine>
 */
function oasNovember(): array
{
    BankStatements::format(BankStatements::plainFormat());
    $statement = BankStatements::import(BankStatements::upload(BankStatements::csv([
        ['12/11/2026', 'Cash deposit', '', '', '500.00'],
        ['20/11/2026', 'Cheque paid', 'CHQ-1001', '5000.00', ''],
    ])), BankStatements::balances(104_500, 100_000), period: new StatementPeriod(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30')));
    assert($statement instanceof BankStatement);

    return array_values(BankStatementLine::query()->where('bank_statement_id', $statement->id)->orderBy('line_no')->get()->all());
}

it('matches an outstanding cheque by its number and a deposit by hand when they present, and the first month completes', function (): void {
    $list = oasOpen();
    [$deposit, $cheque] = oasNovember();
    [$chequeItem, $depositItem] = OutstandingItem::query()->where('outstanding_list_id', $list->id)->orderBy('line_no')->get()->all();
    $bank = BankStatements::bank();

    // The matcher ran on import: the cheque by its number, 25 days after the switch-over.
    $chequeMatch = BankMatch::query()->where('bank_statement_line_id', $cheque->id)->whereNull('voided_at')->sole();
    expect($chequeMatch->journal_line_id)->toBe(BankMatches::ledgerLine($chequeItem->id, 'posted')->id)
        ->and($chequeMatch->method)->toBe(MatchMethod::AutoReference)
        ->and($chequeMatch->status->value)->toBe('confirmed');

    // The deposit is still unmatched, so November cannot complete yet.
    expect(fn () => app(CompleteReconciliation::class)->handle($bank, CarbonImmutable::parse('2026-11-30')))->toThrow(FieldError::class);

    app(MatchByHand::class)->handle($deposit, [BankMatches::ledgerLine($depositItem->id, 'posted')->id => Money::ngultrum(500)]);
    $done = app(CompleteReconciliation::class)->handle($bank, CarbonImmutable::parse('2026-11-30'));
    expect($done->ledger_balance_amount->equals(Money::ngultrum(100_000)))->toBeTrue()
        ->and($done->statement_balance_amount->equals(Money::ngultrum(100_000)))->toBeTrue()
        ->and($done->uncleared_out_amount->isZero())->toBeTrue()
        ->and($done->uncleared_in_amount->isZero())->toBeTrue()
        ->and($done->difference_amount->isZero())->toBeTrue()
        ->and(OpeningReads::settled())->toBeTrue();

    // Voiding the list afterwards takes the entries from under the matches: the reconciliation is in doubt.
    app(VoidOutstandingItems::class)->handle($list, 'Recorded on the wrong bank');
    expect(app(MatchReads::class)->inDoubt($done))->toBeTrue();
});

it('carries an item not yet presented as uncleared, and the month completes with it outstanding', function (): void {
    oasOpen();
    BankStatements::format(BankStatements::plainFormat());
    // Only the deposit is credited in November; the cheque is still out at the month end.
    $statement = BankStatements::import(BankStatements::upload(BankStatements::csv([
        ['12/11/2026', 'Cash deposit', '', '', '500.00'],
    ])), BankStatements::balances(104_500, 105_000), period: new StatementPeriod(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30')));
    assert($statement instanceof BankStatement);
    $deposit = BankStatementLine::query()->where('bank_statement_id', $statement->id)->sole();
    $depositItem = OutstandingItem::query()->where('direction', OutstandingDirection::In->value)->sole();
    app(MatchByHand::class)->handle($deposit, [BankMatches::ledgerLine($depositItem->id, 'posted')->id => Money::ngultrum(500)]);

    $done = app(CompleteReconciliation::class)->handle(BankStatements::bank(), CarbonImmutable::parse('2026-11-30'));
    expect($done->ledger_balance_amount->equals(Money::ngultrum(100_000)))->toBeTrue()
        ->and($done->uncleared_out_amount->equals(Money::ngultrum(5_000)))->toBeTrue()
        ->and($done->statement_balance_amount->equals(Money::ngultrum(105_000)))->toBeTrue()
        ->and($done->difference_amount->isZero())->toBeTrue();
});

it('leaves an outstanding cheque uncleared, and the difference standing, when the line that presents it is set aside (A+B re-review m7)', function (): void {
    $list = oasOpen();
    [, $cheque] = oasNovember();
    $chequeItem = OutstandingItem::query()->where('outstanding_list_id', $list->id)->where('direction', OutstandingDirection::Out->value)->sole();
    $chequeLine = BankMatches::ledgerLine($chequeItem->id, 'posted');

    // The matcher took the cheque; undone and the line set aside, the cheque is outstanding again.
    app(VoidMatch::class)->handle(BankMatch::query()->where('bank_statement_line_id', $cheque->id)->whereNull('voided_at')->sole(), 'Checking it');
    app(SetLineAside::class)->handle($cheque, 'Not ours');
    $reads = app(ReconciliationReads::class);
    $bank = BankStatements::bank();
    $day = CarbonImmutable::parse('2026-11-30');
    $uncleared = array_map(fn (array $item): string => $item['line']->id, $reads->items($bank, $day)['uncleared']);
    $figures = $reads->figures($bank, $day, Money::ngultrum(100_000));

    // The statement still holds the cheque's 5,000, so the difference is the cheque's.
    expect($uncleared)->toContain($chequeLine->id)
        ->and($figures['uncleared_out']->equals(Money::ngultrum(5_000)))->toBeTrue()
        ->and($figures['difference']->equals(Money::ngultrum(5_000)))->toBeTrue();
});

it('takes a list voided before any match and recorded again: only the new items are outstanding, and the month completes', function (): void {
    $first = oasOpen();
    app(VoidOutstandingItems::class)->handle($first, 'The deposit was credited before the switch-over');
    // Recorded again: the cheque alone, the statement 105,000 (the deposit was in the bank's balance after all).
    $list = app(RecordOutstandingItems::class)->handle(LedgerChart::account('1100')->id, Money::ngultrum(105_000), [
        ['date' => CarbonImmutable::parse('2026-10-28'), 'reference' => 'CHQ-1001', 'description' => 'Cheque to a supplier', 'direction' => OutstandingDirection::Out, 'amount' => Money::ngultrum(5_000)],
    ]);
    $cheque = OutstandingItem::query()->where('outstanding_list_id', $list->id)->sole();

    BankStatements::format(BankStatements::plainFormat());
    $statement = BankStatements::import(BankStatements::upload(BankStatements::csv([
        ['20/11/2026', 'Cheque paid', 'CHQ-1001', '5000.00', ''],
    ])), BankStatements::balances(105_000, 100_000), period: new StatementPeriod(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30')));
    assert($statement instanceof BankStatement);
    $line = BankStatementLine::query()->where('bank_statement_id', $statement->id)->sole();

    // The matcher took the new list's cheque, not the voided one's.
    expect(BankMatch::query()->where('bank_statement_line_id', $line->id)->whereNull('voided_at')->sole()->journal_line_id)
        ->toBe(BankMatches::ledgerLine($cheque->id, 'posted')->id);

    $done = app(CompleteReconciliation::class)->handle(BankStatements::bank(), CarbonImmutable::parse('2026-11-30'));
    expect($done->ledger_balance_amount->equals(Money::ngultrum(100_000)))->toBeTrue()
        ->and($done->uncleared_in_amount->isZero())->toBeTrue()
        ->and($done->uncleared_out_amount->isZero())->toBeTrue()
        ->and($done->statement_balance_amount->equals(Money::ngultrum(100_000)))->toBeTrue()
        ->and($done->difference_amount->isZero())->toBeTrue()
        ->and(OpeningReads::settled())->toBeTrue();
});

it('lists an outstanding item not yet presented on the Reconcile screen as an entry of the books', function (): void {
    oasOpen();
    BankStatements::format(BankStatements::plainFormat());
    BankStatements::import(BankStatements::upload(BankStatements::csv([
        ['12/11/2026', 'Cash deposit', '', '', '500.00'],
    ])), BankStatements::balances(104_500, 105_000), period: new StatementPeriod(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-30')));

    Livewire::withQueryParams(['from' => '2026-11-01', 'to' => '2026-11-30'])->test(Account::class, ['account' => BankStatements::bank()])
        ->assertSee('Cheque to a supplier')
        ->assertSee('Fees banked on the last day')
        ->assertSee('/books/opening/outstanding', false);
});
