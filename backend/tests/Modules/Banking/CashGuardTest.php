<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\VoidTransfer;
use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\PayMethod;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\Bills;
use Tests\Support\LockOrder;
use Tests\Support\Postings;

/*
 * The cash guard (full test walk 2, Major 1; the owner's ruling, which widens the ruling over plan note M7 from the
 * petty cash floats to cash on hand): money does not leave cash on hand, or a petty cash float, beyond what it holds
 * on the entry's date or on any day after it, and the refusal says what it holds. Bank accounts are not guarded (an
 * overdraft is real), nor are manual journals. Here: a transfer, the void of a transfer into cash, a bill paid in
 * cash. Fees' refunds paid in cash: RefundTest, DepositRefundPaidTest.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * What $action is refused with: "field|key" and the amount its message names, or null when it goes through.
 *
 * @return array{0: string, 1: string|null}|null
 */
function cashRefusal(Closure $action): ?array
{
    try {
        $action();
    } catch (FieldError $e) {
        $message = (string) __($e->messageKey, $e->replace);
        expect($message)->not->toBe($e->messageKey);
        expect($message)->not->toContain(':available');

        return [$e->field.'|'.$e->messageKey, $e->replace['available'] ?? null];
    }

    return null;
}

/** Nu. $ngultrum of cash received into cash on hand (1010) on $on. */
function cashIn(int $ngultrum, string $on): void
{
    Postings::post(Postings::request([Postings::line('1010', Side::Debit, $ngultrum * 100), Postings::line('4290', Side::Credit, $ngultrum * 100)], $on));
}

it('a transfer out of cash on hand may not take it below nothing, and the refusal says what it holds', function (): void {
    Banking::books();
    cashIn(87_500, '2026-11-02');

    // The walk: Nu. 5,00,000 banked out of Nu. 87,500.
    expect(cashRefusal(fn () => Banking::transfer('1010', '1100', 500_000, fund: false)))->toBe(['amount|banking.transfer.cash_overdrawn', 'Nu. 87,500.00'])
        ->and(cashRefusal(fn () => Banking::transfer('1010', '1100', Money::chhetrum(87_500_01), fund: false)))->toBe(['amount|banking.transfer.cash_overdrawn', 'Nu. 87,500.00'])
        // Into a petty cash float as well as into the bank.
        ->and(cashRefusal(fn () => Banking::transfer('1010', '1020', 87_501, fund: false)))->toBe(['amount|banking.transfer.cash_overdrawn', 'Nu. 87,500.00'])
        ->and(MoneyTransfer::query()->count())->toBe(0)
        ->and(__('banking.transfer.cash_overdrawn', ['available' => 'Nu. 87,500.00']))->toContain('Nu. 87,500.00');

    // All of it may go, and then nothing more.
    Banking::transfer('1010', '1100', 87_500, '2026-11-03');
    expect(Banking::balance('1010')->isZero())->toBeTrue()
        ->and(cashRefusal(fn () => Banking::transfer('1010', '1100', 1, fund: false)))->toBe(['amount|banking.transfer.cash_overdrawn', 'Nu. 0.00']);

    // Every day from the entry date on counts: cash that came in on the 14th cannot be banked on the 10th.
    cashIn(10_000, '2026-11-14');
    expect(cashRefusal(fn () => Banking::transfer('1010', '1100', 4_000, '2026-11-10', fund: false)))->toBe(['amount|banking.transfer.cash_overdrawn', 'Nu. 0.00'])
        ->and(cashRefusal(fn () => Banking::transfer('1010', '1100', 4_000, '2026-11-14')))->toBeNull();

    // The bank is not guarded: an overdraft is real.
    expect(cashRefusal(fn () => Banking::transfer('1100', '1010', 900_000)))->toBeNull()
        ->and(Banking::balance('1100')->compare(Money::zero()))->toBe(-1);
});

it('the void of a transfer into cash on hand may not take it below nothing', function (): void {
    Banking::books();
    $withdrawn = Banking::transfer('1100', '1010', 1_000, '2026-11-05', description: 'Cash drawn');
    Banking::transfer('1010', '1020', 300, '2026-11-08', description: 'Petty cash top-up');

    // Nu. 300 of it has left cash since: taking the Nu. 1,000 back would leave cash at Nu. -300.
    expect(cashRefusal(fn () => app(VoidTransfer::class)->handle($withdrawn, 'Wrong amount')))->toBe(['transfer|banking.transfer.void.cash_overdrawn', 'Nu. 700.00'])
        ->and($withdrawn->fresh()?->voided_at)->toBeNull();

    // A transfer out of cash voided puts money back, so it is never refused; then the first can go.
    app(VoidTransfer::class)->handle(MoneyTransfer::query()->where('description', 'Petty cash top-up')->sole(), 'Never left the safe');
    app(VoidTransfer::class)->handle($withdrawn, 'Wrong amount');
    expect(Banking::balance('1010')->isZero())->toBeTrue();
});

it('a bill paid in cash may not take cash on hand below nothing', function (): void {
    [$school] = Banking::books();
    $supplier = Bills::supplier();
    $bill = Bills::submitted($supplier, 9_000, 'INV-1', '2026-11-03');
    cashIn(5_000, '2026-11-12');
    $pay = fn (int $ngultrum, ?string $on = null, int $withheld = 0): ?array => cashRefusal(fn () => Bills::pay($supplier, [$bill->id => $ngultrum], withheld: $withheld, method: PayMethod::Cash, account: '1010', reference: null, paidOn: $on));

    expect($pay(5_001))->toBe(['paid_from_account_id|payables.payment.cash_overdrawn', 'Nu. 5,000.00'])
        // Dated before the cash came in.
        ->and($pay(1_000, '2026-11-11'))->toBe(['paid_from_account_id|payables.payment.cash_overdrawn', 'Nu. 0.00'])
        ->and(BillPayment::query()->count())->toBe(0);

    // Only what leaves the cash box counts: tax deducted stays in the school. The cash balance lock is taken, after
    // the bills' rows and before the month (review M5).
    $paid = [];
    $locks = LockOrder::record(function () use ($pay, &$paid): void {
        $paid = $pay(5_200, withheld: 200);
    }, balances: true);
    $balance = array_search('cash balance', $locks, true);
    expect($paid)->toBeNull()
        ->and($balance)->toBeInt()
        ->and(in_array('bills update', array_slice($locks, 0, (int) $balance), true))->toBeTrue()
        ->and(in_array('fiscal_periods share', array_slice($locks, 0, (int) $balance), true))->toBeFalse()
        ->and(in_array('fiscal_periods share', array_slice($locks, (int) $balance + 1), true))->toBeTrue()
        ->and(in_array('bills update', array_slice($locks, (int) $balance + 1), true))->toBeFalse()
        ->and(Banking::balance('1010')->isZero())->toBeTrue()
        // The same bill from the bank is never checked.
        ->and(cashRefusal(fn () => Bills::pay($supplier, [$bill->id => 3_800])))->toBeNull();
});
