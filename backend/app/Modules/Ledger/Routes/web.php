<?php

declare(strict_types=1);

use App\Modules\Ledger\Livewire\Accounts;
use App\Modules\Ledger\Livewire\Approvals;
use App\Modules\Ledger\Livewire\BooksSetup;
use App\Modules\Ledger\Livewire\Budgets;
use App\Modules\Ledger\Livewire\GeneralLedger;
use App\Modules\Ledger\Livewire\JournalDrafts;
use App\Modules\Ledger\Livewire\Journals;
use App\Modules\Ledger\Livewire\Mappings;
use App\Modules\Ledger\Livewire\OpeningBalances;
use App\Modules\Ledger\Livewire\OutstandingItems;
use App\Modules\Ledger\Livewire\Periods;
use App\Modules\Ledger\Livewire\Reports;
use App\Modules\Ledger\Livewire\TrialBalance;
use Illuminate\Support\Facades\Route;

// Ledger screens, inside the /s/{school:slug} group (auth, school.web).

// The ledger's start route (switch.startRoute): it is how the ledger gets switched on, so it has no `module:ledger`.
Route::livewire('/books/setup', BooksSetup::class)->middleware('can:ledger.setup.manage')->name('ledger.books.setup');

// The chart of accounts and its mappings (design 3.11, 7.2): the accountant's (ledger.setup.manage), with the ledger on.
Route::prefix('books')->name('ledger.')->middleware(['can:ledger.setup.manage', 'module:ledger'])->group(function (): void {
    Route::livewire('/accounts', Accounts\Index::class)->name('accounts');
    Route::livewire('/accounts/new', Accounts\Form::class)->name('accounts.create');
    Route::livewire('/accounts/{account}/edit', Accounts\Form::class)->name('accounts.edit');
    Route::livewire('/mappings', Mappings::class)->name('mappings');
});

// The journals (design 7.2): the list and one journal, read only, for whoever may see the books (ledger.journal.view:
// the accountant, the principal, the school admin and support; never a facilitator).
Route::prefix('books')->name('ledger.')->middleware(['can:ledger.journal.view', 'module:ledger'])->group(function (): void {
    Route::livewire('/journals', Journals\Index::class)->name('journals');
    Route::livewire('/journals/{journal}', Journals\Show::class)->name('journals.show');
    // The months and their close (design 3.12, 3.15; plan G4): Close and Reopen by permission, on the screen and in the Actions.
    Route::livewire('/periods', Periods::class)->name('periods');
});

// The general ledger and the trial balance (design 7.2, 8.1), read only with Export (ledger.report.view).
Route::prefix('books')->name('ledger.')->middleware(['can:ledger.report.view', 'module:ledger'])->group(function (): void {
    Route::livewire('/ledger', GeneralLedger::class)->name('general');
    Route::livewire('/trial-balance', TrialBalance::class)->name('trial');
    // The financial statements (plan G1): income and expenditure and the balance sheet.
    Route::livewire('/reports', Reports::class)->name('reports');
});

// Manual journals (design 3.11, 7.2; D42): the drafts by status, a new one and one draft (read only once it is no
// longer a draft), the accountant's (ledger.journal.post).
Route::prefix('books')->name('ledger.')->middleware(['can:ledger.journal.post', 'module:ledger'])->group(function (): void {
    Route::livewire('/manual-journals', JournalDrafts\Index::class)->name('manual');
    Route::livewire('/manual-journals/new', JournalDrafts\Form::class)->name('manual.create');
    Route::livewire('/manual-journals/{draft}/edit', JournalDrafts\Form::class)->name('manual.edit');
    // The opening balances: the old books' trial balance, the opening journal and the opening check (design 3.16; L4).
    Route::livewire('/opening', OpeningBalances::class)->name('opening');
    // A bank's cheques and deposits outstanding at switch-over (Phase F review I-3).
    Route::livewire('/opening/outstanding', OutstandingItems::class)->name('outstanding');
});

// The manual journals waiting for the principal's decision, when the school wants approval (ledger.control.override).
Route::prefix('books')->name('ledger.')->middleware(['can:ledger.control.override', 'module:ledger'])->group(function (): void {
    Route::livewire('/approvals/journals', Approvals\Journals::class)->name('approvals.journals');
});

// Budgets (design 3.13, 7.2; D49): the budgets by year and status, a new one and one budget (its grid, read only once it
// is no longer a draft), the accountant's (ledger.budget.manage).
Route::prefix('books')->name('ledger.')->middleware(['can:ledger.budget.manage', 'module:ledger'])->group(function (): void {
    Route::livewire('/budgets', Budgets\Index::class)->name('budgets');
    Route::livewire('/budgets/new', Budgets\Form::class)->name('budgets.create');
    Route::livewire('/budgets/{budget}/edit', Budgets\Form::class)->name('budgets.edit');
});

// The budgets waiting for the principal's decision (ledger.budget.approve).
Route::prefix('books')->name('ledger.')->middleware(['can:ledger.budget.approve', 'module:ledger'])->group(function (): void {
    Route::livewire('/approvals/budgets', Approvals\Budgets::class)->name('approvals.budgets');
});
