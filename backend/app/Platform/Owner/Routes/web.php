<?php

declare(strict_types=1);

use App\Platform\Owner\Livewire\CreateSchool;
use App\Platform\Owner\Livewire\Schools;
use Illuminate\Support\Facades\Route;

// The owner area, inside the /owner group (web, auth, owner; no tenancy). There is no other route to school data.

Route::livewire('/', Schools::class)->name('owner.schools');
Route::livewire('/schools/create', CreateSchool::class)->name('owner.schools.create');
