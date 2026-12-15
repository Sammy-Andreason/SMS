<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

// Fees' v1 API, under /api/v1 (routes/api.php): the parent app's fees and payment proof (Stage 2 part 3). Fees is
// switchable, so its routes carry `module:fees` after `school`.
Route::middleware(['auth:sanctum', 'school', 'module:fees'])->prefix('schools/{school}')->group(function (): void {
    // The child fees and claims routes join in tasks F3 and F4.
});
