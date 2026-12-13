<?php

declare(strict_types=1);

use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\Livewire\Finalise;
use App\Modules\Attendance\Livewire\Reports;
use App\Modules\Attendance\Livewire\Review;
use App\Modules\Attendance\Livewire\Settings;
use Illuminate\Support\Facades\Route;

// Attendance's staff screens, inside the /s/{school:slug} group (auth, school.web). Always on (no switch), so its
// routes carry no `module:` middleware. The reports open to staff who see sections (S203); whom they see is
// ReportAccess's, checked on every request by the components. The held-for-review list, month finalise and the
// settings (B7) each open to their own permission, which their components check on every request too.
Route::prefix('attendance')->name('attendance.')->group(function (): void {
    Route::livewire('/reports', Reports\Index::class)->middleware('can:'.AttendancePermission::REPORTS_VIEW_OWN)->name('reports');
    Route::livewire('/reports/sections/{section}', Reports\Section::class)->middleware('can:'.AttendancePermission::REPORTS_VIEW_OWN)->name('reports.section');
    Route::livewire('/review', Review::class)->middleware('can:'.AttendancePermission::REVIEW_DECIDE)->name('review');
    Route::livewire('/finalise', Finalise::class)->middleware('can:'.AttendancePermission::MONTH_FINALISE)->name('finalise');
    Route::livewire('/settings', Settings::class)->middleware('can:'.AttendancePermission::SETTINGS_MANAGE)->name('settings');
});
