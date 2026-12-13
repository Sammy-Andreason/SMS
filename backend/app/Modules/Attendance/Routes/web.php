<?php

declare(strict_types=1);

use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\Livewire\Reports;
use Illuminate\Support\Facades\Route;

// Attendance's staff screens, inside the /s/{school:slug} group (auth, school.web). Always on (no switch), so its
// routes carry no `module:` middleware. The reports open to staff who see sections (S203); whom they see is
// ReportAccess's, checked on every request by the components.
Route::prefix('attendance')->name('attendance.')->group(function (): void {
    Route::livewire('/reports', Reports\Index::class)->middleware('can:'.AttendancePermission::REPORTS_VIEW_OWN)->name('reports');
    Route::livewire('/reports/sections/{section}', Reports\Section::class)->middleware('can:'.AttendancePermission::REPORTS_VIEW_OWN)->name('reports.section');
});
