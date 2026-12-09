<?php

use App\Platform\Identity\Http\LocalSignInController;
use App\Platform\Identity\LocalSignIn;
use Illuminate\Support\Facades\Route;

// Local development only: routes/web.php loads this file in the local environment and nowhere else (LocalSignIn).
// No `{school}` parameter, so it is not a tenant route; `signed` refuses a tampered or expired link.

Route::get('/dev/sign-in', LocalSignInController::class)->middleware('signed')->name(LocalSignIn::ROUTE);
