<?php

declare(strict_types=1);

use App\Platform\Settings\Livewire\Modules;
use App\Platform\Settings\Livewire\SchoolProfile;
use Illuminate\Support\Facades\Route;

// The school's settings, inside the /s/{school:slug} group (auth, school.web): the school admin's.

Route::prefix('settings')->name('platform.settings.')->group(function (): void {
    Route::livewire('/school', SchoolProfile::class)->middleware('can:settings.school.manage')->name('school');
    Route::livewire('/modules', Modules::class)->middleware('can:settings.modules.manage')->name('modules');
});
