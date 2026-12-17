<?php

declare(strict_types=1);

use App\Modules\Overview\Http\Api\V1\ApprovalsController;
use App\Modules\Overview\Http\Api\V1\LeaveRequestsController;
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

        // What waits for the caller's decision (G1; G3 counts the leave requests apart).
        Route::get('approvals', [ApprovalsController::class, 'index'])->can(PermissionRegistry::APPROVALS_VIEW);

        // Staff leave approvals (G3), under Part 2's own permission, named as text: Overview imports only Leave's
        // contracts (P38). The request's id is in the query or the body, not the path: a path parameter must bind a
        // typed model (RouteWalker) and Overview may not name Leave's (P140). All four sit under the one noun
        // `leave-requests` (P141). The decides take an Idempotency-Key and share Part 2's allowance of leave writes a
        // person (throttle:leave.writes, P132).
        $decide = 'leave.request.decide';
        Route::get('leave-requests', [LeaveRequestsController::class, 'index'])->can($decide);
        Route::get('leave-requests/show', [LeaveRequestsController::class, 'show'])->can($decide);
        Route::post('leave-requests/approve', [LeaveRequestsController::class, 'approve'])
            ->can($decide)->middleware(['throttle:leave.writes', 'idempotent']);
        Route::post('leave-requests/reject', [LeaveRequestsController::class, 'reject'])
            ->can($decide)->middleware(['throttle:leave.writes', 'idempotent']);
    });
});
