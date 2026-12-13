<?php

declare(strict_types=1);

use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\Http\Api\V1\SyncController;
use Illuminate\Support\Facades\Route;

// Attendance's v1 API, under /api/v1 (routes/api.php). Always on (no switch), so its routes carry no `module:`
// middleware. Later tasks add the report and child leave routes.
Route::middleware(['auth:sanctum', 'school'])->prefix('schools/{school}/attendance')->group(function (): void {
    // One permission for the route (RouteWalker); each session and event is checked on its own (S25). No
    // Idempotency-Key: the event ids are the idempotency (ARCH 6.3).
    Route::get('sync', [SyncController::class, 'pull'])->can(AttendancePermission::SYNC);
    Route::post('sync', [SyncController::class, 'push'])->can(AttendancePermission::SYNC);
});
