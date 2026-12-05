<?php

declare(strict_types=1);

use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Models\Supplier;
use App\Platform\Files\FileStore;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;
use Tests\Support\LedgerChart;
use Tests\Support\Money\ChecksBooksAfterEach;

/*
 * What the database holds of a bill payment whatever writes it (plan E3, A4; Review Focus 1), as sms_app: an
 * allocation never takes a bill beyond its total (allocations of payments that stand), is only of an approved bill of
 * the payment's supplier, and a payment's allocations add up to its amount and the tax deducted; a recorded payment and
 * its allocations never change but by its void and its voucher, each set once.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** A payment row of $supplier written past the Action (as sms_app): Nu. $ngultrum by transfer from the bank, nothing deducted. */
function rawBillPayment(Supplier $supplier, int $ngultrum, int $withheld = 0): string
{
    $id = (string) Str::uuid7();
    DB::table('bill_payments')->insert([
        'id' => $id, 'school_id' => $supplier->school_id, 'supplier_id' => $supplier->id, 'voucher_no' => 'PV-X-'.substr($id, -6),
        'paid_on' => '2026-11-14', 'entry_date' => '2026-11-14', 'method' => 'bank_transfer', 'paid_from_account_id' => LedgerChart::account('1100')->id,
        'reference' => 'FT-1', 'reference_key' => 'FT1', 'amount' => $ngultrum * 100, 'withheld_amount' => $withheld * 100,
        'recorded_by_user_id' => Bill::query()->firstOrFail()->submitted_by_user_id, 'recorded_at' => now(), 'payload_hash' => 'x', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

function rawAllocation(string $paymentId, Bill $bill, int $ngultrum): void
{
    DB::table('bill_payment_allocations')->insert([
        'id' => (string) Str::uuid7(), 'school_id' => $bill->school_id, 'bill_payment_id' => $paymentId, 'bill_id' => $bill->id, 'amount' => $ngultrum * 100,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('an allocation beyond the bill is refused by the database', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('payments are written past the Action, so they have no journals');
    Bills::books();
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $waiting = Bills::submitted($druk, 40_000, 'INV-2');
    $theirs = Bills::submitted(Bills::supplier('Tashi Hardware'), 2_000, 'T-1');

    // Beyond the total at once; then beyond what another standing payment left.
    expectViolation(function () use ($druk, $paper): void {
        rawAllocation(rawBillPayment($druk, 4_501), $paper, 4_501);
    }, 'bill_payment_allocations_within_bill');
    $first = rawBillPayment($druk, 4_000);
    rawAllocation($first, $paper, 4_000);
    expectViolation(function () use ($druk, $paper): void {
        rawAllocation(rawBillPayment($druk, 501), $paper, 501);
    }, 'bill_payment_allocations_within_bill');

    // Once the first payment is voided its allocation no longer counts.
    DB::table('bill_payments')->where('id', $first)->update(['voided_at' => now(), 'voided_by_user_id' => $paper->submitted_by_user_id, 'void_reason' => 'Wrong']);
    $second = rawBillPayment($druk, 4_500);
    rawAllocation($second, $paper, 4_500);

    // A bill waiting for the principal, and another supplier's bill, are never paid.
    expectViolation(fn () => rawAllocation(rawBillPayment($druk, 100), $waiting, 100), 'bill_payment_allocations_within_bill');
    expectViolation(fn () => rawAllocation(rawBillPayment($druk, 100), $theirs, 100), 'bill_payment_allocations_within_bill');

    // A paid bill is not voided past its payment either.
    expectViolation(fn () => DB::table('bills')->where('id', $paper->id)->update(['status' => 'void', 'voided_at' => now(), 'voided_by_user_id' => $paper->submitted_by_user_id, 'void_reason' => 'Wrong']), 'bills_void_unpaid');
});

it('a payment\'s allocations add up to its amount and the tax deducted', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('payments are written past the Action, so they have no journals');
    Bills::books();
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');

    // Nu. 4,250 paid and Nu. 250 deducted settle Nu. 4,500; an allocation of Nu. 4,250 alone is refused at commit.
    expectViolation(fn () => rawAllocation(rawBillPayment($druk, 4_250, 250), $paper, 4_250), 'bill_payment_allocations_sum', atCommit: true);
    expectViolation(fn () => rawBillPayment($druk, 4_250, 250), 'bill_payment_allocations_sum_count', atCommit: true);
    DB::transaction(function () use ($druk, $paper): void {
        rawAllocation(rawBillPayment($druk, 4_250, 250), $paper, 4_500);
        runDeferredChecks();
    });

    // Tax deducted is never negative, and a payment always pays something.
    expectViolation(fn () => rawBillPayment($druk, 100, -1), 'bill_payments_withheld_amount_sign');
    expectViolation(fn () => rawBillPayment($druk, 0), 'bill_payments_amount_sign');
});

it('a recorded payment cannot be changed', function (): void {
    [$school] = Bills::books();
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $payment = Bills::pay($druk, [$paper->id => 4_500]);
    $allocation = DB::table('bill_payment_allocations')->where('bill_payment_id', $payment->id)->sole();

    foreach (['amount' => 1, 'withheld_amount' => 1, 'paid_on' => '2026-11-13', 'voucher_no' => 'PV-9', 'reference' => 'FT-2', 'paid_from_account_id' => LedgerChart::account('1010')->id, 'supplier_id' => Bills::supplier('Tashi')->id] as $column => $value) {
        expectViolation(fn () => DB::table('bill_payments')->where('id', $payment->id)->update([$column => $value]), 'bill_payments_freeze');
    }
    expect(fn () => DB::transaction(fn () => DB::table('bill_payments')->where('id', $payment->id)->delete()))->toThrow(QueryException::class);
    // Its allocations are insert-only: the app role holds no UPDATE or DELETE on them.
    expect(fn () => DB::transaction(fn () => DB::table('bill_payment_allocations')->where('id', $allocation->id)->update(['amount' => 1])))->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => DB::transaction(fn () => DB::table('bill_payment_allocations')->where('id', $allocation->id)->delete()))->toThrow(QueryException::class, 'permission denied');

    // The voucher is named once.
    $voucher = $payment->fresh()?->voucher_file_id;
    expect($voucher)->not->toBeNull();
    $other = app(FileStore::class)->putGenerated('%PDF-1.4', 'payables', 'application/pdf', 'other.pdf');
    expectViolation(fn () => DB::table('bill_payments')->where('id', $payment->id)->update(['voucher_file_id' => $other->id]), 'bill_payments_freeze');

    // A cheque or a transfer carries its number, cash none; a half-written void is refused.
    expectViolation(fn () => DB::table('bill_payments')->where('id', $payment->id)->update(['voided_at' => now()]), 'bill_payments_void_complete');
    ChecksBooksAfterEach::leaveUnchecked('a payment row is written past the Action below');
    expectViolation(function () use ($druk): void {
        $id = rawBillPayment($druk, 100);
        DB::table('bill_payments')->where('id', $id)->update(['method' => 'cheque']);
    }, 'bill_payments_freeze');
    expectViolation(fn () => DB::table('bill_payments')->insert([
        ...(array) DB::table('bill_payments')->where('id', $payment->id)->first(), 'id' => (string) Str::uuid7(), 'voucher_no' => 'PV-Y', 'method' => 'cash', 'voucher_file_id' => null,
    ]), 'bill_payments_reference_by_method');
    expectViolation(fn () => DB::table('bill_payments')->insert([
        ...(array) DB::table('bill_payments')->where('id', $payment->id)->first(), 'id' => (string) Str::uuid7(), 'voucher_no' => 'PV-Z', 'entry_date' => '2026-11-01', 'voucher_file_id' => null,
    ]), 'bill_payments_entry_not_before_paid');
    expect(BillPayment::query()->count())->toBe(1);
    unset($school);
});
