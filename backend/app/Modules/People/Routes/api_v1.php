<?php

declare(strict_types=1);

use App\Modules\People\Http\Api\V1\ChildrenController;
use App\Modules\People\Http\Api\V1\MySectionsController;
use App\Modules\People\Http\Api\V1\StudentSelfController;
use Illuminate\Support\Facades\Route;

// People's v1 API, under /api/v1 (routes/api.php): a parent's children, a facilitator's sections, a student's own record.
Route::middleware(['auth:sanctum', 'school'])->prefix('schools/{school}')->group(function (): void {
    Route::get('children', [ChildrenController::class, 'index'])->can('app.children.view');
    // app.sections.view is School's permission (its manifest); the sections' facilitator and students are People's.
    Route::get('my-sections', [MySectionsController::class, 'index'])->can('app.sections.view');
    Route::get('student/me', [StudentSelfController::class, 'show'])->can('app.student.self');
});
