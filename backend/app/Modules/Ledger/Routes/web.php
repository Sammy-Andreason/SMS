<?php

declare(strict_types=1);

use App\Modules\Ledger\Livewire\Accounts;
use App\Modules\Ledger\Livewire\BooksSetup;
use App\Modules\Ledger\Livewire\Mappings;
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
