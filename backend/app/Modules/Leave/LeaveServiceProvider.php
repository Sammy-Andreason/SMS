<?php

declare(strict_types=1);

namespace App\Modules\Leave;

use App\Modules\Leave\Contracts\LeaveApprovals;
use App\Modules\Leave\Contracts\StaffAway;
use App\Modules\Leave\Contracts\StaffToday;
use App\Modules\Leave\Ledger\LeaveLedgerWriter;
use App\Modules\Leave\Models\LeavePolicyVersion;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\Support\DeciderNames;
use App\Modules\Leave\Support\LeaveApprovalsService;
use App\Modules\Leave\Support\StaffAwayFromLeave;
use App\Modules\Leave\Support\StaffTodayFromDays;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

/**
 * Leave's bindings: its screens' views, audit subject names, and the transaction events the ledger writer's lock
 * check follows. The contracts other modules use (Contracts\) are bound here as they are built.
 */
class LeaveServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Part 3's principal routes decide leave through this (L5, N12).
        $this->app->bind(LeaveApprovals::class, LeaveApprovalsService::class);
        // Part 3's principal app and the school home read the staff board through this (D1).
        $this->app->bind(StaffToday::class, StaffTodayFromDays::class);
        // Attendance's roll call hands a class facilitator's sections to the principal through this (D2, N3).
        $this->app->bind(StaffAway::class, StaffAwayFromLeave::class);
        // Each decider's name read once a request or job (review Minor 8).
        $this->app->scoped(DeciderNames::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/Resources/views', 'leave');
        Livewire::addNamespace('leave', classNamespace: 'App\\Modules\\Leave\\Livewire');

        // Stable audit subject names (merged into the map; never class names).
        Relation::morphMap([
            'leave.type' => LeaveType::class,
            'leave.policy_version' => LeavePolicyVersion::class,
            'leave.request' => LeaveRequest::class,
            'leave.staff_day' => StaffAttendanceDay::class,
        ]);

        // The ledger writer's remembered staff row locks follow the transactions that hold them (LeaveLedgerWriter).
        Event::listen(TransactionCommitted::class, fn (TransactionCommitted $event) => LeaveLedgerWriter::transactionEnded($event->connection, committed: true));
        Event::listen(TransactionRolledBack::class, fn (TransactionRolledBack $event) => LeaveLedgerWriter::transactionEnded($event->connection, committed: false));
    }
}
