<?php

declare(strict_types=1);

use App\Modules\Payables\Livewire\Start;
use App\Modules\Payables\Livewire\Suppliers;
use Illuminate\Support\Facades\Route;

// Payables screens, inside the /s/{school:slug} group (auth, school.web). Suppliers are the accountant's
// (payables.supplier.manage, design 6.1).

// The start route (switch.startRoute): it is how Payables gets switched on, so it has no `module:payables`.
Route::livewire('/payables/start', Start::class)->middleware('can:payables.supplier.manage')->name('payables.start');

Route::prefix('payables')->name('payables.')->middleware(['can:payables.supplier.manage', 'module:payables'])->group(function (): void {
    Route::livewire('/suppliers', Suppliers\Index::class)->name('suppliers');
    Route::livewire('/suppliers/new', Suppliers\Form::class)->name('suppliers.create');
    Route::livewire('/suppliers/{supplier}/edit', Suppliers\Form::class)->name('suppliers.edit');
});
