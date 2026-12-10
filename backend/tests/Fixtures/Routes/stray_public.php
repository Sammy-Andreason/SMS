<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

// The canary of PublicSiteRoutesTest: a public page loaded under /site/{site} without school.public (so no school is
// set and no module switch is checked). The public route rules must report it.

Route::get('/stray', fn (): string => 'stray')->name('stray');
