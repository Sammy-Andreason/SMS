<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\VoidTransfer;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Ledger\Actions\PostManualJournal;
use App\Modules\Ledger\Actions\PostOpeningJournal;
use App\Modules\Ledger\Actions\ReverseJournal;
use App\Modules\Ledger\Actions\SaveOpeningFigures;
use App\Modules\Ledger\Contracts\MoneyLine;
use App\Modules\Ledger\Contracts\MoneyLines;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Payables\Actions\VoidBillPayment;
use App\Platform\Database\Transactions;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\Bills;
use Tests\Support\FeePayments;
use Tests\Support\LedgerChart;
use Tests\Support\ManualJournals;

/*
 * The journal lines on a money account as Banking's matcher reads them (plan F3a, M2, M3): every money kind the ledger
 * knows (bank, cash on hand, petty cash), each with its journal's number, date and source key, its side and amount.
 * A line of a reversed journal and a line of its reversal are cancelled (they clear each other), whatever posted them;
 * a line of the opening journal is marked opening (no statement shows it, L4 carry).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-20 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * The money lines on the account with $code, everything posted up to the end of 2027, read as
 * "journal source type event side amount cancelled/opening".
 *
 * @return list<string>
 */
function moneyLinesOn(string $code, ?string $from = null, string $to = '2027-12-31'): array
{
    return array_map(fn (MoneyLine $line): string => moneyLineText($line), app(MoneyLines::class)->on(LedgerChart::account($code)->id, $from === null ? null : CarbonImmutable::parse($from), CarbonImmutable::parse($to)));
}

function moneyLineText(MoneyLine $line): string
{
    return implode(' ', [$line->sourceType, $line->sourceEvent, $line->side->value, $line->amount->formatPlain(), $line->cancelled ? 'cancelled' : 'stands', $line->opening ? 'opening' : 'posted']);
}

it('lists the lines on every kind of money account, with their journal, side and amount', function (): void {
    Banking::books();
    // Cash banked: cash on hand (1010) to the bank (1100); then a petty cash (1020) top-up from the bank.
    Banking::transfer('1010', '1100', 5_000, on: '2026-11-10', description: 'Cash banked');
    Banking::transfer('1100', '1020', 1_000, on: '2026-11-12', description: 'Petty cash top-up');

    expect(moneyLinesOn('1100'))->toBe(['banking.transfer recorded debit 5000.00 stands posted', 'banking.transfer recorded credit 1000.00 stands posted'])
        // The cash the helper brought into the box first (the cash guard), then the transfer out of it.
        ->and(moneyLinesOn('1010'))->toBe(['tests.source recorded debit 5000.00 stands posted', 'banking.transfer recorded credit 5000.00 stands posted'])
        ->and(moneyLinesOn('1020'))->toBe(['banking.transfer recorded debit 1000.00 stands posted'])
        // From and to are the entry dates, both days counted.
        ->and(moneyLinesOn('1100', '2026-11-11'))->toBe(['banking.transfer recorded credit 1000.00 stands posted'])
        ->and(moneyLinesOn('1100', '2026-11-10', '2026-11-11'))->toBe(['banking.transfer recorded debit 5000.00 stands posted'])
        ->and(moneyLinesOn('1100', '2026-11-12', '2026-11-12'))->toBe(['banking.transfer recorded credit 1000.00 stands posted']);

    $line = app(MoneyLines::class)->on(LedgerChart::account('1100')->id, null, CarbonImmutable::parse('2026-11-30'))[0];
    $posted = JournalLine::query()->findOrFail($line->id);
    $journal = Journal::query()->findOrFail($posted->journal_id);
    expect($line->journalId)->toBe($posted->journal_id)
        ->and($line->journalNo)->toBe($journal->journal_no)
        ->and($line->entryDate->toDateString())->toBe('2026-11-10')
        ->and($line->sourceId)->toBe($journal->source_id)
        ->and($line->description)->toBe('Cash banked')
        ->and($line->accountId)->toBe(LedgerChart::account('1100')->id);
});

it('refuses an account that is not a money account', function (): void {
    Banking::books();

    expect(fn () => app(MoneyLines::class)->on(LedgerChart::account('5120')->id, null, CarbonImmutable::parse('2026-11-30')))->toThrow(LogicException::class);
});

it('finds lines by id on money accounts only, of this school only', function (): void {
    [$school] = Banking::books();
    $transfer = Banking::transfer('1010', '1100', 5_000, on: '2026-11-10');
    $bank = app(MoneyLines::class)->on(LedgerChart::account('1100')->id, null, CarbonImmutable::parse('2026-11-30'))[0];
    $other = JournalLine::query()->where('journal_id', $bank->journalId)->where('id', '!=', $bank->id)->sole();

    expect(array_map(moneyLineText(...), app(MoneyLines::class)->byIds([$bank->id, $other->id, 'not-a-uuid', (string) Str::uuid7()])))
        ->toBe([$bank->id => 'banking.transfer recorded debit 5000.00 stands posted', $other->id => 'banking.transfer recorded credit 5000.00 stands posted'])
        ->and(app(MoneyLines::class)->byIds([]))->toBe([]);

    // Another school sees none of them.
    [$elsewhere] = Banking::books();
    expect(app(MoneyLines::class)->byIds([$bank->id]))->toBe([])
        ->and($transfer->school_id)->toBe($school->id)
        ->and($elsewhere->id)->not->toBe($school->id);
});

it('cancels both lines of a voided fee payment', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);
    FeePayments::record([[$pema->student_id, 2_000]], ref: 'MB-1002');
    app(VoidPayment::class)->handle($payment, 'Entered twice');

    expect(moneyLinesOn('1100'))->toBe([
        'fees.payment recorded debit 14000.00 cancelled posted',
        'fees.payment recorded debit 2000.00 stands posted',
        'fees.payment voided credit 14000.00 cancelled posted',
    ]);
});

it('cancels both lines of a voided bill payment', function (): void {
    Banking::books();
    $supplier = Bills::supplier();
    $bill = Bills::submitted($supplier, 4_500, 'INV-1');
    $payment = Bills::pay($supplier, [$bill->id => 4_500]);
    Bills::pay($supplier, [Bills::submitted($supplier, 1_000, 'INV-2')->id => 1_000], reference: 'FT-1002');
    app(VoidBillPayment::class)->handle($payment, 'Paid twice');

    expect(moneyLinesOn('1100'))->toBe([
        'payables.bill_payment recorded credit 4500.00 cancelled posted',
        'payables.bill_payment recorded credit 1000.00 stands posted',
        'payables.bill_payment voided debit 4500.00 cancelled posted',
    ]);
});

it('cancels both lines of a voided transfer on both accounts', function (): void {
    Banking::books();
    $transfer = Banking::transfer('1010', '1100', 5_000, on: '2026-11-10');
    app(VoidTransfer::class)->handle($transfer, 'Wrong amount');

    expect(moneyLinesOn('1100'))->toBe(['banking.transfer recorded debit 5000.00 cancelled posted', 'banking.transfer voided credit 5000.00 cancelled posted'])
        ->and(moneyLinesOn('1010'))->toBe(['tests.source recorded debit 5000.00 stands posted', 'banking.transfer recorded credit 5000.00 cancelled posted', 'banking.transfer voided debit 5000.00 cancelled posted']);
});

it('cancels both lines of a reversed manual journal', function (): void {
    Banking::books();
    $first = app(PostManualJournal::class)->handle(ManualJournals::stationery('2026-11-10', 700));
    app(PostManualJournal::class)->handle(ManualJournals::stationery('2026-11-11', 300));
    app(ReverseJournal::class)->handle($first->id, 'Entered twice');

    expect(moneyLinesOn('1100'))->toBe([
        'ledger.manual posted credit 700.00 cancelled posted',
        'ledger.manual reversed debit 700.00 cancelled posted',
        'ledger.manual posted credit 300.00 stands posted',
    ]);
});

it('marks a line of the opening journal as opening', function (): void {
    Banking::books();
    app(SaveOpeningFigures::class)->handle([
        ['account_id' => LedgerChart::account('1100')->id, 'side' => Side::Debit, 'amount' => Money::ngultrum(250_000)],
        ['account_id' => LedgerChart::account('3100')->id, 'side' => Side::Credit, 'amount' => Money::ngultrum(250_000)],
    ]);
    app(PostOpeningJournal::class)->handle();
    Banking::transfer('1010', '1100', 5_000, on: '2026-11-10');

    expect(moneyLinesOn('1100'))->toBe(['ledger.opening posted debit 250000.00 stands opening', 'banking.transfer recorded debit 5000.00 stands posted']);
});

it('names the partner of a cancelled line on the same account, line for line, and the day the reversal was posted', function (): void {
    Banking::books();
    // Two lines on the bank in one manual journal: each pairs with its own mirror, not the other.
    $journal = app(PostManualJournal::class)->handle(ManualJournals::draft([
        ManualJournals::line('5120', Side::Debit, 100_000),
        ManualJournals::line('1100', Side::Credit, 60_000),
        ManualJournals::line('1100', Side::Credit, 40_000),
    ], '2026-11-10'));
    // Reversed four days later (a reversal the Ledger dates itself sits on its original's day while that month is open).
    Transactions::run(fn () => app(Poster::class)->reverse($journal, CarbonImmutable::parse('2026-11-14'), 'Entered twice', 'reversed'));
    $standing = Banking::transfer('1010', '1100', 5_000, on: '2026-11-12');

    $lines = app(MoneyLines::class)->on(LedgerChart::account('1100')->id, null, CarbonImmutable::parse('2026-11-30'));
    $text = array_map(fn (MoneyLine $line): string => $line->amount->formatPlain().' '.$line->side->value.' '.($line->cancelledOn?->toDateString() ?? 'none'), $lines);
    $byText = array_combine($text, $lines);

    expect($text)->toBe(['600.00 credit 2026-11-14', '400.00 credit 2026-11-14', '5000.00 debit none', '600.00 debit 2026-11-14', '400.00 debit 2026-11-14'])
        ->and($byText['600.00 credit 2026-11-14']->entryDate->toDateString())->toBe('2026-11-10')
        ->and($byText['600.00 credit 2026-11-14']->partnerId)->toBe($byText['600.00 debit 2026-11-14']->id)
        ->and($byText['600.00 debit 2026-11-14']->partnerId)->toBe($byText['600.00 credit 2026-11-14']->id)
        ->and($byText['400.00 credit 2026-11-14']->partnerId)->toBe($byText['400.00 debit 2026-11-14']->id)
        ->and($byText['400.00 debit 2026-11-14']->partnerId)->toBe($byText['400.00 credit 2026-11-14']->id)
        ->and($byText['5000.00 debit none']->partnerId)->toBeNull()
        ->and($byText['5000.00 debit none']->sourceId)->toBe($standing->id)
        // byIds() reads the same.
        ->and(app(MoneyLines::class)->byIds([$byText['600.00 credit 2026-11-14']->id])[$byText['600.00 credit 2026-11-14']->id]->partnerId)->toBe($byText['600.00 debit 2026-11-14']->id);
});
