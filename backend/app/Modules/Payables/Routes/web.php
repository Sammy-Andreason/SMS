<?php

declare(strict_types=1);

use App\Modules\Payables\Livewire\Approvals;
use App\Modules\Payables\Livewire\Bills;
use App\Modules\Payables\Livewire\OpeningBills;
use App\Modules\Payables\Livewire\Payments;
use App\Modules\Payables\Livewire\PettyCash;
use App\Modules\Payables\Livewire\Reports;
use App\Modules\Payables\Livewire\Start;
use App\Modules\Payables\Livewire\Suppliers;
use Illuminate\Support\Facades\Route;

// Payables screens, inside the /s/{school:slug} group (auth, school.web). Suppliers and bills are the accountant's
// (payables.supplier.manage, payables.bill.manage); the bills waiting above the approval limit the principal's
// (payables.bill.approve, design 6.1).

// The start route (switch.startRoute): it is how Payables gets switched on, so it has no `module:payables`.
Route::livewire('/payables/start', Start::class)->middleware('can:payables.supplier.manage')->name('payables.start');

Route::prefix('payables')->name('payables.')->middleware(['can:payables.supplier.manage', 'module:payables'])->group(function (): void {
    Route::livewire('/suppliers', Suppliers\Index::class)->name('suppliers');
    Route::livewire('/suppliers/new', Suppliers\Form::class)->name('suppliers.create');
    Route::livewire('/suppliers/{supplier}/edit', Suppliers\Form::class)->name('suppliers.edit');
});

Route::prefix('payables')->name('payables.')->middleware(['can:payables.bill.manage', 'module:payables'])->group(function (): void {
    Route::livewire('/bills', Bills\Index::class)->name('bills');
    Route::livewire('/bills/new', Bills\Form::class)->name('bills.create');
    Route::livewire('/bills/{bill}/edit', Bills\Form::class)->name('bills.edit');

    // Suppliers' opening bills (design 3.16, D46; plan E2b): the list and the form, read only once the switch-over
    // month is closed. The Ledger's opening check links here.
    Route::livewire('/opening-bills', OpeningBills::class)->name('opening');
});

// One bill's page (plan E2b): read by whoever sees the payables books (payables.report.view: the accountant, the
// principal, the school admin and support), as a fee receipt is; what it offers is each Action's own permission (Edit
// and Submit the accountant's, Void an approved bill the principal's, withdrawing a waiting one its maker's).
Route::livewire('/payables/bills/{bill}', Bills\Show::class)->middleware(['can:payables.report.view', 'module:payables'])->name('payables.bills.show');

Route::livewire('/payables/approvals', Approvals\Bills::class)->middleware(['can:payables.bill.approve', 'module:payables'])->name('payables.approvals');
// The bills above the principal's limit (pilot plan B1.3): the same page, told its tier by the route, a director's
// (payables.bill.approve_high).
Route::livewire('/payables/approvals/high', Approvals\Bills::class)->defaults('tier', 'high')->middleware(['can:payables.bill.approve_high', 'module:payables'])->name('payables.approvals.high');

// Paying bills and the payments list (plan E3): the accountant's (payables.bill.pay).
Route::prefix('payables')->name('payables.')->middleware(['can:payables.bill.pay', 'module:payables'])->group(function (): void {
    Route::livewire('/pay', Payments\Pay::class)->name('pay');
    Route::livewire('/payments', Payments\Index::class)->name('payments');
});

// One payment's page, its voucher and Void (plan E3): read by whoever sees the payables books (payables.report.view), as
// a bill's page is, since after the day it was recorded only the principal voids it (D20, ruling 4); Void asks
// VoidBillPayment, and opening the stored voucher is for whoever may read the page.
Route::livewire('/payables/payments/{payment}', Payments\Show::class)->middleware(['can:payables.report.view', 'module:payables'])->name('payables.payments.show');

// Petty cash (plan E4, M6): the float's page and one voucher's page are read by whoever sees the payables books
// (payables.report.view), as a bill's or a payment's page, since after the day it was recorded only the principal voids
// a voucher (D20); recording a voucher and counting the cash are the accountant's (payables.pettycash.spend). Each
// Action checks its own permission again.
Route::prefix('payables/petty-cash')->name('payables.')->middleware(['can:payables.report.view', 'module:payables'])->group(function (): void {
    Route::livewire('/', PettyCash\Index::class)->name('petty_cash');
    Route::livewire('/vouchers/{voucher}', PettyCash\Show::class)->name('petty_cash.show');
});
Route::prefix('payables/petty-cash')->name('payables.petty_cash.')->middleware(['can:payables.pettycash.spend', 'module:payables'])->group(function (): void {
    Route::livewire('/voucher', PettyCash\Voucher::class)->name('voucher');
    Route::livewire('/count', PettyCash\Count::class)->name('count');
});

// The payables reports (design 8.1; plan E5): read and exported by whoever sees the payables books (payables.report.view).
Route::livewire('/payables/reports', Reports::class)->middleware(['can:payables.report.view', 'module:payables'])->name('payables.reports');
