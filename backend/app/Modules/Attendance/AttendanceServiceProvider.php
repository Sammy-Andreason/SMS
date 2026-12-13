<?php

declare(strict_types=1);

namespace App\Modules\Attendance;

use App\Modules\Attendance\Contracts\RollCallTakers;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\Support\RollCallTakersFromQuery;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;

/** Attendance's bindings: the contracts other modules use (S47). */
class AttendanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Who takes a section's roll call, for other modules (Leave, Overview).
        $this->app->bind(RollCallTakers::class, RollCallTakersFromQuery::class);
    }

    public function boot(): void
    {
        // Stable audit subject names (merged into the map; never class names).
        Relation::morphMap([
            'attendance.session' => AttendanceSession::class,
        ]);
    }
}
