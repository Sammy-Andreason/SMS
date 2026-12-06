<?php

declare(strict_types=1);

use App\Modules\Banking\Livewire\Accounts;
use App\Modules\Banking\Livewire\Adjustments;
use App\Modules\Banking\Livewire\Start;
use App\Modules\Banking\Livewire\Transfers;
use Illuminate\Support\Facades\Route;

// Banking screens, inside the /s/{school:slug} group (auth, school.web). The bank accounts' details and the forms are
// the accountant's (banking.account.manage, banking.transfer.create); the transfers and adjustments lists are read by
// whoever sees the books (banking.report.view), since after the day a transfer was recorded only the principal voids
// it (D20). Each Action checks its own permission again.

// The start route (switch.startRoute): it is how Banking gets switched on, so it has no `module:banking`.
Route::livewire('/banking/start', Start::class)->middleware('can:banking.account.manage')->name('banking.start');

Route::prefix('banking')->name('banking.')->middleware(['can:banking.account.manage', 'module:banking'])->group(function (): void {
    Route::livewire('/accounts', Accounts\Index::class)->name('accounts');
    Route::livewire('/accounts/{account}/edit', Accounts\Form::class)->name('accounts.edit');
});

Route::prefix('banking')->name('banking.')->middleware(['can:banking.report.view', 'module:banking'])->group(function (): void {
    Route::livewire('/transfers', Transfers\Index::class)->name('transfers');
    Route::livewire('/adjustments', Adjustments\Index::class)->name('adjustments');
});

Route::prefix('banking')->name('banking.')->middleware(['can:banking.transfer.create', 'module:banking'])->group(function (): void {
    // Reads `from`, `to`, `amount`, `date` and `reference` as defaults (petty cash's Top up, plan M6; F3b's bank line).
    Route::livewire('/transfers/new', Transfers\Form::class)->name('transfers.create');
    Route::livewire('/adjustments/new', Adjustments\Form::class)->name('adjustments.create');
});
