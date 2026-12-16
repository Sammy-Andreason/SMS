<?php

declare(strict_types=1);

use App\Modules\Leave\Http\Api\V1\StaffAttendanceController;
use App\Modules\Leave\LeavePermission;
use Illuminate\Support\Facades\Route;

// Leave's v1 API, under /api/v1 (routes/api.php): check-in, the staff member's days, leave types, balances and
// requests (tasks L3, L4). Always on (no switch), so its routes carry no `module:` middleware.
Route::middleware(['auth:sanctum', 'school'])->prefix('schools/{school}')->group(function (): void {
    // A staff member's own days (L3). No Idempotency-Key on the check-in: a second one answers the same day (T33).
    Route::post('staff-attendance/check-in', [StaffAttendanceController::class, 'checkIn'])->can(LeavePermission::CHECK_IN);
    Route::get('staff-attendance/me', [StaffAttendanceController::class, 'me'])->can(LeavePermission::CHECK_IN);
});
