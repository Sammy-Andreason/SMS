<?php

declare(strict_types=1);

use App\Modules\People\Livewire\Staff;
use Illuminate\Support\Facades\Route;

// Staff screens, inside the /s/{school:slug} group (auth, school.web).

Route::livewire('/staff', Staff\Index::class)->middleware('can:people.staff.view')->name('people.staff');
Route::livewire('/staff/create', Staff\Form::class)->middleware('can:people.staff.manage')->name('people.staff.create');
Route::livewire('/staff/{staff}/edit', Staff\Form::class)->middleware('can:people.staff.manage')->name('people.staff.edit');
