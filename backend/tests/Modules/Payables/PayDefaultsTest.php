<?php

declare(strict_types=1);

use App\Modules\Payables\Livewire\Payments\Pay;
use App\Modules\Payables\Models\BillPayment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;
use Tests\Support\LedgerChart;

/*
 * Pay bills opened from a bank line (plan M4, F3b): the query may carry the line's amount, date, reference and the
 * bank's ledger account id. The date, reference and account are starting values; the amount is shown as a hint (the
 * bills ticked make the amount). Nothing is paid without the accountant's Save; a value the form would not take is
 * ignored.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    Queue::fake();
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('pay bills opens with the date, reference and bank of the bank line, and shows its amount', function (): void {
    Bills::books();
    $druk = Bills::supplier();
    $bill = Bills::submitted($druk, 4_500, 'INV-1');
    $bank = LedgerChart::account('1100')->id;

    $pay = Livewire::withQueryParams(['amount' => '4500.00', 'date' => '2026-11-13', 'reference' => 'FT 7001', 'account' => $bank])
        ->test(Pay::class)
        ->assertSet('paidOn', '2026-11-13')
        ->assertSet('reference', 'FT 7001')
        ->assertSet('account', $bank)
        ->assertSee(__('payables.pay.bank_line_amount', ['amount' => 'Nu. 4,500.00']));
    expect(BillPayment::query()->count())->toBe(0);

    $pay->set('supplier', $druk->id)->set("bills.{$bill->id}.pay", true)->call('save')->assertHasNoErrors();
    $payment = BillPayment::query()->sole();
    expect($payment->paid_on->toDateString())->toBe('2026-11-13')
        ->and($payment->reference)->toBe('FT 7001')
        ->and($payment->paid_from_account_id)->toBe($bank);
});

it('pay bills ignores a default it would not take', function (): void {
    Bills::books();

    Livewire::withQueryParams(['amount' => 'lots', 'date' => 'yesterday', 'reference' => str_repeat('X', 300), 'account' => LedgerChart::account('1020')->id])
        ->test(Pay::class)
        ->assertSet('paidOn', '2026-11-15')
        ->assertSet('reference', '')
        ->assertSet('account', '')
        ->assertDontSee(__('payables.pay.bank_line_amount', ['amount' => '']))
        ->assertHasNoErrors();
});
