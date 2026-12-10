<?php

declare(strict_types=1);

use App\Modules\Website\Livewire\Start;
use Illuminate\Support\Facades\Route;

// Website staff screens, inside the /s/{school:slug} group (auth, school.web), all under website.manage. Each Action
// checks it again. Every other staff route of the module goes in a group with prefix `website`, names `website.*` and
// middleware ['can:website.manage', 'module:website'] (later tasks).

// The start route (switch.startRoute): it is how the website gets switched on, so it has no `module:website`.
Route::livewire('/website/start', Start::class)->middleware('can:website.manage')->name('website.start');
