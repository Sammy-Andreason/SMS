<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

// Overview's v1 API, under /api/v1 (routes/api.php): the principal's today and approvals (Stage 2 part 3). Always on
// (no switch, P37), so its routes carry no `module:` middleware.
Route::middleware(['auth:sanctum', 'school'])->prefix('schools/{school}')->group(function (): void {
    // The today and approvals routes join in tasks G1 to G3.
});
