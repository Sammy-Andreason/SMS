<?php

declare(strict_types=1);

namespace App\Modules\Leave\Livewire\StaffAttendance;

use App\Modules\Leave\Actions\MarkStaffDay;
use App\Modules\Leave\Contracts\StaffToday;
use App\Modules\Leave\Contracts\StaffTodayRow;
use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\People\Models\Staff;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/staff-attendance?day=` (plan D1; staff.attendance.view, checked on every request): the staff board on a day
 * (StaffToday, prototype StaffTodayScreen), today unless an earlier day is chosen, in four groups with their counts:
 * not marked yet, absent, on leave (with the type and last day of approved leave) and present (with the time they came
 * in). Each row shows the person's position and whether the office marked the day. A staff.attendance.mark holder
 * has Present, Absent and Leave on each row (MarkStaffDay, which checks the permission and the day again). Opening the
 * screen writes nothing.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    #[Url]
    public string $day = '';

    public function boot(): void
    {
        $this->requirePermission(LeavePermission::ATTENDANCE_VIEW);
    }

    public function mount(): void
    {
        $this->day = $this->shownDay()->toDateString();
    }

    /** A day typed or picked: one still to come, or not a date, shows today. */
    public function updatedDay(): void
    {
        $this->day = $this->shownDay()->toDateString();
    }

    /** Marks $staffId's shown day $status (present, absent or leave); a refusal shows above the board. */
    public function mark(string $staffId, string $status): void
    {
        $this->requirePermission(LeavePermission::ATTENDANCE_MARK);
        $mark = StaffDayStatus::tryFrom($status);
        abort_if($mark === null || ! Str::isUuid($staffId), 404);
        $staff = Staff::query()->findOrFail($staffId);

        $done = $this->attempt(fn () => app(MarkStaffDay::class)->handle($staff, $this->shownDay(), $mark));
        if ($done) {
            $this->showSaved(__('staff_attendance.board.marked.'.$mark->value, ['name' => $staff->name]));
        }
    }

    public function render(StaffToday $staffToday, SchoolClock $clock): View
    {
        $day = $this->shownDay();
        $view = $staffToday->on($day);
        $row = fn (StaffTodayRow $row): array => ['id' => $row->staffId, 'name' => $row->name, 'note' => $this->note($row, $clock)];

        return view('leave::livewire.staff-attendance', [
            'groups' => [
                ['key' => 'not_marked', 'title' => __('staff_attendance.board.not_marked', ['count' => count($view->notMarked)]), 'rows' => array_map($row, $view->notMarked)],
                ['key' => 'absent', 'title' => __('staff_attendance.board.absent', ['count' => count($view->absent)]), 'rows' => array_map($row, $view->absent)],
                ['key' => 'leave', 'title' => __('staff_attendance.board.on_leave', ['count' => count($view->onLeave)]), 'rows' => array_map($row, $view->onLeave)],
                ['key' => 'present', 'title' => __('staff_attendance.board.present', ['count' => count($view->present)]), 'rows' => array_map($row, $view->present)],
            ],
            'dayLabel' => $day->format('D j M Y'),
            'today' => $clock->today()->toDateString(),
            'mayMark' => $this->may(LeavePermission::ATTENDANCE_MARK),
        ])->title(__('staff_attendance.board.title'));
    }

    /** The day shown: the one chosen when it is a date not after today, else today. */
    private function shownDay(): CarbonImmutable
    {
        $today = app(SchoolClock::class)->today();
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->day) !== 1) {
            return $today;
        }
        $chosen = CarbonImmutable::createFromFormat('!Y-m-d', $this->day);

        return $chosen === null || $chosen->toDateString() !== $this->day || $this->day > $today->toDateString() ? $today : $chosen;
    }

    /** What a row says under the name: the position, then when they came in, the office's mark, or the leave. */
    private function note(StaffTodayRow $row, SchoolClock $clock): string
    {
        if ($row->leaveTypeName !== null && $row->leaveUntil !== null) {
            return __('staff_attendance.board.leave_until', ['type' => $row->leaveTypeName, 'date' => $row->leaveUntil->format('j F')]);
        }

        $parts = [$row->position ?? __('staff_attendance.board.no_position')];
        if ($row->checkedInAt !== null) {
            $parts[] = __('staff_attendance.board.in_at', ['time' => $clock->local($row->checkedInAt)->format('H:i')]);
        }
        if ($row->markedByOffice) {
            $parts[] = __('staff_attendance.board.by_office');
        }

        return implode(' · ', $parts);
    }
}
