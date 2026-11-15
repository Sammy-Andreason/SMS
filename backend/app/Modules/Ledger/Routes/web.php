<?php

declare(strict_types=1);

use App\Modules\Ledger\Livewire\BooksSetup;
use Illuminate\Support\Facades\Route;

// Ledger screens, inside the /s/{school:slug} group (auth, school.web).

// The ledger's start route (switch.startRoute): it is how the ledger gets switched on, so it has no `module:ledger`.
Route::livewire('/books/setup', BooksSetup::class)->middleware('can:ledger.setup.manage')->name('ledger.books.setup');
