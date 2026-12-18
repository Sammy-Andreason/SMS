<?php

declare(strict_types=1);

use App\Modules\Leave\Http\Api\V1\BalancesController;
use App\Modules\Leave\Http\Api\V1\LeaveTypesController;
use App\Modules\Leave\Http\Api\V1\MyLeaveController;
use App\Modules\Leave\Http\Api\V1\StaffAttendanceController;
use App\Modules\Leave\LeavePermission;
use Illuminate\Support\Facades\Route;

// Leave's v1 API, under /api/v1 (routes/api.php): check-in, the staff member's days, leave types, balances and
// requests (tasks L3, L4). Always on (no switch), so its routes carry no `module:` middleware.
Route::middleware(['auth:sanctum', 'school'])->prefix('schools/{school}')->group(function (): void {
    // A staff member's own days (L3). No Idempotency-Key on the check-in: a second one answers the same day (T33).
    // Every write here shares one allowance a person (throttle:leave.writes, review Minor 9).
    Route::post('staff-attendance/check-in', [StaffAttendanceController::class, 'checkIn'])->can(LeavePermission::CHECK_IN)->middleware('throttle:leave.writes');
    Route::get('staff-attendance/me', [StaffAttendanceController::class, 'me'])->can(LeavePermission::CHECK_IN);

    // A staff member's own leave (L4): the types, their balances, their requests. The create takes a client id; the
    // cancel an Idempotency-Key.
    Route::prefix('leave')->group(function (): void {
        Route::get('types', [LeaveTypesController::class, 'index'])->can(LeavePermission::REQUEST_CREATE);
        Route::get('balances', [BalancesController::class, 'index'])->can(LeavePermission::REQUEST_CREATE);
        Route::get('requests', [MyLeaveController::class, 'index'])->can(LeavePermission::REQUEST_CREATE);
        Route::post('requests', [MyLeaveController::class, 'store'])->can(LeavePermission::REQUEST_CREATE)->middleware('throttle:leave.writes');
        Route::get('requests/{request}', [MyLeaveController::class, 'show'])->can(LeavePermission::REQUEST_CREATE);
        Route::post('requests/{request}/cancel', [MyLeaveController::class, 'cancel'])
            ->can(LeavePermission::REQUEST_CREATE)->middleware(['throttle:leave.writes', 'idempotent']);
    });
});
