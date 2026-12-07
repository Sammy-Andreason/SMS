<?php

declare(strict_types=1);

use App\Modules\Banking\Livewire\Accounts;
use App\Modules\Banking\Livewire\Adjustments;
use App\Modules\Banking\Livewire\Reconcile;
use App\Modules\Banking\Livewire\Reports;
use App\Modules\Banking\Livewire\Start;
use App\Modules\Banking\Livewire\Statements;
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
    // The bank's statement format (F2, D44): the column map, and a try of it on a file.
    Route::livewire('/accounts/{account}/format', Accounts\Format::class)->name('accounts.format');
});

Route::prefix('banking')->name('banking.')->middleware(['can:banking.report.view', 'module:banking'])->group(function (): void {
    Route::livewire('/transfers', Transfers\Index::class)->name('transfers');
    Route::livewire('/adjustments', Adjustments\Index::class)->name('adjustments');
    // Reconcile (F3b): whoever sees the books sees the banks and their lines; matching, confirming, undoing a match and
    // creating a missing entry need banking.reconcile, checked by the screen and by each Action.
    Route::livewire('/reconcile', Reconcile\Index::class)->name('reconcile.index');
    Route::livewire('/reconcile/{account}', Reconcile\Account::class)->name('reconcile');
    // The banking reports (F4): the reconciliation statement and the items not yet matched, read and exported by
    // whoever sees the books.
    Route::livewire('/reports', Reports::class)->name('reports');
});

Route::prefix('banking')->name('banking.')->middleware(['can:banking.transfer.create', 'module:banking'])->group(function (): void {
    // Reads `from`, `to`, `amount`, `date` and `reference` as defaults (petty cash's Top up, plan M6; F3b's bank line).
    Route::livewire('/transfers/new', Transfers\Form::class)->name('transfers.create');
    Route::livewire('/adjustments/new', Adjustments\Form::class)->name('adjustments.create');
});

// Bank statements (F2): the list, the import (upload, preview, Import) and one statement; the accountant's.
Route::prefix('banking')->name('banking.')->middleware(['can:banking.statement.import', 'module:banking'])->group(function (): void {
    Route::livewire('/statements', Statements\Index::class)->name('statements');
    Route::livewire('/statements/import', Statements\Import::class)->name('statements.import');
    Route::livewire('/statements/{statement}', Statements\Show::class)->name('statements.show');
});
