<?php

declare(strict_types=1);

use App\Modules\Banking\Livewire\Transfers\Form as TransferForm;
use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Payables\Livewire\Bills\Form as BillForm;
use App\Modules\Payables\Livewire\Payments\Pay;
use App\Modules\Payables\Livewire\PettyCash\Voucher;
use App\Modules\Payables\Livewire\Suppliers\Form as SupplierForm;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Models\PettyCashVoucher;
use App\Modules\Payables\Models\Supplier;
use Livewire\Livewire;
use Tests\Support\Banking;
use Tests\Support\Bills;
use Tests\Support\PettyCash;

/*
 * Live test M8: a form sent with several fields missing or wrong marks every one of them at once, each with the
 * message it already had, and saves nothing.
 */

it('marks every missing or wrong field of Add supplier at once', function (): void {
    Bills::books();

    Livewire::test(SupplierForm::class)->set('phone', '12')->set('email', 'not an email')->set('paymentTermsDays', 'soon')
        ->call('save')->assertHasErrors(['name', 'phone', 'email', 'paymentTermsDays']);
    expect(Supplier::query()->count())->toBe(0);
});

it('marks every missing field of New bill at once', function (): void {
    Bills::books();

    Livewire::test(BillForm::class)->set('billDate', '')->set('lines.0.account', '')->set('lines.0.amount', 'abc')->set('lines.0.description', 'Paper')
        ->call('save')->assertHasErrors(['supplier', 'billDate', 'description', 'lines.0.account', 'lines.0.amount']);
    expect(Bill::query()->count())->toBe(0);
});

it('marks every missing field of Pay bills at once', function (): void {
    Bills::books();

    Livewire::test(Pay::class)->set('account', '')->set('reference', '')->set('paidOn', '')
        ->call('save')->assertHasErrors(['supplier', 'account', 'reference', 'paidOn']);
    expect(BillPayment::query()->count())->toBe(0);
});

it('marks every missing field of New transfer at once', function (): void {
    Banking::books();

    Livewire::test(TransferForm::class)->set('from', '')->set('to', '')->set('date', '')->set('amount', '')->set('description', '')
        ->call('save')->assertHasErrors(['from', 'to', 'date', 'amount', 'description']);
    expect(MoneyTransfer::query()->count())->toBe(0);
});

it('marks every missing field of a petty cash voucher at once', function (): void {
    Bills::books();
    PettyCash::fund(1_000);

    Livewire::test(Voucher::class)->set('spentOn', '')->set('payee', '')->set('description', '')->set('expenseAccount', '')->set('amount', '')
        ->call('save')->assertHasErrors(['spentOn', 'payee', 'description', 'expenseAccount', 'amount']);
    expect(PettyCashVoucher::query()->count())->toBe(0);
});
