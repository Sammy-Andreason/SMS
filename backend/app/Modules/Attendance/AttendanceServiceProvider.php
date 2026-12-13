<?php

declare(strict_types=1);

namespace App\Modules\Attendance;

use App\Modules\Attendance\Console\RebuildSummariesCommand;
use App\Modules\Attendance\Contracts\RollCallStatus;
use App\Modules\Attendance\Contracts\RollCallTakers;
use App\Modules\Attendance\Events\AttendanceBatchApplied;
use App\Modules\Attendance\Listeners\AlertAbsences;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\Models\ChildLeaveRequest;
use App\Modules\Attendance\Models\MonthFinalisation;
use App\Modules\Attendance\Queries\RollCallDay;
use App\Modules\Attendance\Support\RollCallTakersFromQuery;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

/**
 * Attendance's bindings: the contracts other modules use (S47), the absence alerts' listener, the report screens'
 * views and the summaries' rebuild command.
 */
class AttendanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Who takes a section's roll call, for other modules (Leave, Overview).
        $this->app->bind(RollCallTakers::class, RollCallTakersFromQuery::class);
        // A day's roll call, for the principal's today in part 3 (B6).
        $this->app->bind(RollCallStatus::class, RollCallDay::class);
    }

    public function boot(): void
    {
        // After a sync push commits: the absence alerts and the "present after all" notes of today's roll call (S29).
        Event::listen(AttendanceBatchApplied::class, AlertAbsences::class);

        $this->loadViewsFrom(__DIR__.'/Resources/views', 'attendance');
        Livewire::addNamespace('attendance', classNamespace: 'App\\Modules\\Attendance\\Livewire');

        $this->commands([RebuildSummariesCommand::class]);

        // Stable audit subject names (merged into the map; never class names).
        Relation::morphMap([
            'attendance.session' => AttendanceSession::class,
            'attendance.child_leave' => ChildLeaveRequest::class,
            'attendance.month_finalisation' => MonthFinalisation::class,
        ]);
    }
}
