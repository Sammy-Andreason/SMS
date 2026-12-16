<?php

declare(strict_types=1);

use App\Modules\Overview\Http\Api\V1\ApprovalsController;
use App\Modules\Overview\Http\Api\V1\TodayController;
use App\Modules\Overview\OverviewPermission as P;
use App\Platform\Authorization\PermissionRegistry;
use Illuminate\Support\Facades\Route;

// Overview's v1 API, under /api/v1 (routes/api.php): the principal's today and approvals (Stage 2 part 3). Always on
// (no switch, P37), so its routes carry no `module:` middleware.
Route::middleware(['auth:sanctum', 'school'])->prefix('schools/{school}')->group(function (): void {
    Route::prefix('overview')->group(function (): void {
        // Today (G1; G2 adds the staff): the roll calls, and "remind" for the ones not taken (an Idempotency-Key).
        Route::get('today', [TodayController::class, 'show'])->can(P::TODAY_VIEW);
        Route::post('roll-call/remind', [TodayController::class, 'remind'])->can(P::ROLL_CALL_REMIND)->middleware('idempotent');

        // What waits for the caller's decision (G1; G3 adds leave requests).
        Route::get('approvals', [ApprovalsController::class, 'index'])->can(PermissionRegistry::APPROVALS_VIEW);
    });
});
