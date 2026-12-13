<?php

declare(strict_types=1);

use App\Modules\School\Http\Api\V1\CalendarController;
use Illuminate\Support\Facades\Route;

// School's v1 API, under /api/v1 (routes/api.php). The calendar every role reads (the apps).
Route::middleware(['auth:sanctum', 'school'])->prefix('schools/{school}')->group(function (): void {
    Route::get('calendar', [CalendarController::class, 'show'])->can('school.calendar.view');
});
