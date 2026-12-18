<?php

declare(strict_types=1);

use App\Modules\Leave\Livewire\Balances;
use App\Modules\Leave\Livewire\Requests;
use App\Modules\Leave\Livewire\StaffAttendance;
use App\Modules\Leave\Livewire\Types;
use Illuminate\Support\Facades\Route;

// Leave's staff screens, inside the /s/{school:slug} group (auth, school.web): leave types, balances, requests and
// staff days (tasks L1 to D1). Always on (no switch), so its routes carry no `module:` middleware.

// The leave types, their yearly policies and the month the leave year starts (L1).
Route::prefix('leave')->name('leave.')->middleware('can:leave.types.manage')->group(function (): void {
    Route::livewire('/types', Types\Index::class)->name('types');
    Route::livewire('/types/create', Types\Form::class)->name('types.create');
    Route::livewire('/types/{type}/edit', Types\Form::class)->name('types.edit');
});

// The leave balances: every staff member's, and one person's with their ledger lines and Adjust (L2).
Route::prefix('leave')->name('leave.')->middleware('can:leave.balance.view_all')->group(function (): void {
    Route::livewire('/balances', Balances\Index::class)->name('balances');
    Route::livewire('/staff/{staff}', Balances\Staff::class)->name('staff');
});

// The leave requests waiting for a decision and those decided, and one request with Approve and Reject (L5). The
// approvals inbox links the list (LeaveRequestsQueue::ROUTE).
Route::prefix('leave')->name('leave.')->middleware('can:leave.request.decide')->group(function (): void {
    Route::livewire('/requests', Requests\Index::class)->name('approvals');
    Route::livewire('/requests/{request}', Requests\Show::class)->name('requests.show');
});

// The staff board on a day, and the office's marks (D1). The home card "Staff today" links here.
Route::livewire('/staff-attendance', StaffAttendance\Index::class)->middleware('can:staff.attendance.view')->name('leave.staff_attendance');
