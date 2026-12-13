<?php

declare(strict_types=1);

use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\Http\Api\V1\ChildLeaveController;
use App\Modules\Attendance\Http\Api\V1\LeaveQueueController;
use App\Modules\Attendance\Http\Api\V1\ReportsController;
use App\Modules\Attendance\Http\Api\V1\SyncController;
use Illuminate\Support\Facades\Route;

// Attendance's v1 API, under /api/v1 (routes/api.php). Always on (no switch), so its routes carry no `module:`
// middleware.
Route::middleware(['auth:sanctum', 'school'])->prefix('schools/{school}')->group(function (): void {
    Route::prefix('attendance')->group(function (): void {
        // One permission for the route (RouteWalker); each session and event is checked on its own (S25). No
        // Idempotency-Key: the event ids are the idempotency (ARCH 6.3).
        Route::get('sync', [SyncController::class, 'pull'])->can(AttendancePermission::SYNC);
        Route::post('sync', [SyncController::class, 'push'])->can(AttendancePermission::SYNC);

        // Reports (B6): a student's for every reader (whom they may see is ReportAccess's), a section's for staff who
        // see sections (S203), and today's absentees.
        Route::get('reports/students/{student}', [ReportsController::class, 'student'])->can(AttendancePermission::REPORTS_VIEW);
        Route::get('reports/sections/{section}', [ReportsController::class, 'section'])->can(AttendancePermission::REPORTS_VIEW_OWN);
        Route::get('reports/absent-today', [ReportsController::class, 'absentToday'])->can(AttendancePermission::REPORTS_VIEW);

        // The roll-call taker's child leave (B5).
        Route::get('leave-requests', [LeaveQueueController::class, 'index'])->can(AttendancePermission::CHILD_LEAVE_DECIDE);
        Route::post('leave-requests/{leaveRequest}/accept', [LeaveQueueController::class, 'accept'])
            ->can(AttendancePermission::CHILD_LEAVE_DECIDE)->middleware('idempotent');
        Route::post('leave-requests/{leaveRequest}/decline', [LeaveQueueController::class, 'decline'])
            ->can(AttendancePermission::CHILD_LEAVE_DECIDE)->middleware('idempotent');
    });

    // A parent's leave for their own child (B5): the create takes a client id; the cancel an Idempotency-Key.
    Route::get('children/{student}/leave-requests', [ChildLeaveController::class, 'index'])->can(AttendancePermission::CHILD_LEAVE_REQUEST);
    Route::post('children/{student}/leave-requests', [ChildLeaveController::class, 'store'])->can(AttendancePermission::CHILD_LEAVE_REQUEST);
    Route::post('children/{student}/leave-requests/{leaveRequest}/cancel', [ChildLeaveController::class, 'cancel'])
        ->can(AttendancePermission::CHILD_LEAVE_REQUEST)->middleware('idempotent');
});
