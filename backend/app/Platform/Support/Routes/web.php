<?php

declare(strict_types=1);

use App\Platform\Support\Livewire\SupportAccess;
use Illuminate\Support\Facades\Route;

// Support access, inside the /s/{school:slug} group (auth, school.web): the school admin's alone.

Route::livewire('/support', SupportAccess::class)->middleware('can:platform.support.manage')->name('platform.support');
