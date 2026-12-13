<?php

declare(strict_types=1);

namespace App\Modules\Attendance;

use App\Modules\Attendance\Contracts\RollCallTakers;
use App\Modules\Attendance\Events\AttendanceBatchApplied;
use App\Modules\Attendance\Listeners\AlertAbsences;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\Models\ChildLeaveRequest;
use App\Modules\Attendance\Support\RollCallTakersFromQuery;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/** Attendance's bindings: the contracts other modules use (S47), and the absence alerts' listener. */
class AttendanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Who takes a section's roll call, for other modules (Leave, Overview).
        $this->app->bind(RollCallTakers::class, RollCallTakersFromQuery::class);
    }

    public function boot(): void
    {
        // After a sync push commits: the absence alerts and the "present after all" notes of today's roll call (S29).
        Event::listen(AttendanceBatchApplied::class, AlertAbsences::class);

        // Stable audit subject names (merged into the map; never class names).
        Relation::morphMap([
            'attendance.session' => AttendanceSession::class,
            'attendance.child_leave' => ChildLeaveRequest::class,
        ]);
    }
}
