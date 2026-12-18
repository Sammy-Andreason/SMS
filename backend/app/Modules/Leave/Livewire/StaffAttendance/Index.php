<?php

declare(strict_types=1);

namespace App\Modules\Leave\Livewire\StaffAttendance;

use App\Modules\Leave\Actions\MarkStaffDay;
use App\Modules\Leave\Contracts\StaffToday;
use App\Modules\Leave\Contracts\StaffTodayRow;
use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Queries\StaffDayStatuses;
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
 * not marked yet, absent, on leave (with the type and last day of approved leave; the last day alone for support, owner
 * decision D38) and present (with the time they came in). Each row shows the person's position and whether the
 * office marked the day. A staff.attendance.mark holder has Present, Absent and Leave on each row, only Present on a
 * row of approved leave (T216) (MarkStaffDay, which checks the permission and the day again). Each press sends the group the row was drawn in, so a check-in made
 * since the board was drawn is not overwritten unseen (review Minor 1). On a day nobody works (a weekend, an
 * "everyone is off" closure, or a students-away day when no one works during student breaks) the board says so in words,
 * with no buttons, and no group unless someone has a row that day (browser test I3). On a students-away day someone
 * works (a students-only closure, a weekday outside the academic year) it lists only those whose working day it is,
 * under a line saying how many they are; a row of someone else, written before, shows without buttons (design
 * 2026-12-18). Opening the screen writes nothing.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** The board's groups, in its order (T189): the group a row is drawn in is sent with each press. */
    private const array GROUPS = ['not_marked', 'absent', 'leave', 'present'];

    #[Url]
    public string $day = '';

    public function boot(): void
    {
        $this->requirePermission(LeavePermission::ATTENDANCE_VIEW);
    }

    public function mount(): void
    {
        $this->showDay();
    }

    /** A day typed or picked: one still to come, or not a date, shows today, and the board says why (browser test M1). */
    public function updatedDay(): void
    {
        $this->showDay();
    }

    private function showDay(): void
    {
        $shown = $this->shownDay()->toDateString();
        $this->resetErrorBag('day');
        if ($this->day !== '' && $this->day !== $shown) {
            $this->addError('day', __('staff_attendance.board.day_shows_today'));
        }
        $this->day = $shown;
    }

    /**
     * Marks $staffId's shown day $status (present, absent or leave), from a row drawn in the group $was; a refusal
     * shows above the board.
     */
    public function mark(string $staffId, string $status, string $was): void
    {
        $this->requirePermission(LeavePermission::ATTENDANCE_MARK);
        $mark = StaffDayStatus::tryFrom($status);
        abort_if($mark === null || ! Str::isUuid($staffId) || ! in_array($was, self::GROUPS, true), 404);
        $staff = Staff::query()->findOrFail($staffId);

        $done = $this->attempt(fn () => app(MarkStaffDay::class)->handle($staff, $this->shownDay(), $mark, $was === 'present'));
        if ($done) {
            $this->showSaved(__('staff_attendance.board.marked.'.$mark->value, ['name' => $staff->name]));
        }
    }

    public function render(StaffToday $staffToday, SchoolClock $clock, StaffDayStatuses $statuses): View
    {
        $day = $this->shownDay();
        $view = $staffToday->on($day);
        $schoolDay = $statuses->isSchoolDay($day);
        // Whose working day it is: everyone's on a school day, on a students-away day those who work during breaks.
        $working = array_flip($statuses->workingOn($day));
        $open = $schoolDay || $working !== [];
        // Each group keyed by the status its rows' buttons press (none for not marked), in the board's order (T189).
        $lists = array_combine(self::GROUPS, [$view->notMarked, $view->absent, $view->onLeave, $view->present]);
        $groups = [];
        foreach ($lists as $key => $rows) {
            $row = fn (StaffTodayRow $row): array => [
                'id' => $row->staffId,
                'name' => $row->name,
                'note' => $this->note($row, $key === 'present', $clock),
                // Approved leave (told by its last day: support reads no type, D38) decides the day over any mark but
                // present (T216). No mark at all on a day that is not theirs to work (MarkStaffDay refuses it).
                'marks' => match (true) {
                    ! isset($working[$row->staffId]) => [],
                    $row->leaveUntil === null => ['present', 'absent', 'leave'],
                    default => ['present'],
                },
            ];
            $groups[] = ['key' => $key, 'title' => __('staff_attendance.board.'.$key, ['count' => count($rows)]), 'rows' => array_map($row, $rows)];
        }

        // Nobody's working day: the groups only when someone has a row that day (one from before it stopped being one).
        $anyone = array_filter($lists) !== [];

        return view('leave::livewire.staff-attendance', [
            'groups' => $open || $anyone ? $groups : [],
            'notSchoolDay' => $open ? null : __('staff_attendance.board.not_a_school_day', ['date' => $day->format('j M')]),
            'studentsAway' => $open && ! $schoolDay ? __('staff_attendance.board.students_away', ['date' => $day->format('j M'), 'count' => count($working)]) : null,
            'dayLabel' => $day->format('D j M Y'),
            'today' => $clock->today()->toDateString(),
            'mayMark' => $open && $this->may(LeavePermission::ATTENDANCE_MARK),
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

    /**
     * What a row says under the name: the position, then when they came in (worded as a past arrival on a row that is
     * not $present, review Minor 1), the office's mark, or the leave.
     */
    private function note(StaffTodayRow $row, bool $present, SchoolClock $clock): string
    {
        if ($row->leaveUntil !== null) {
            // Support is told only that it is leave (D38).
            return __('staff_attendance.board.leave_until', ['type' => $row->leaveTypeName ?? __('staff_attendance.board.on_leave'), 'date' => $row->leaveUntil->format('j F')]);
        }

        $parts = [$row->position ?? __('staff_attendance.board.no_position')];
        if ($row->checkedInAt !== null) {
            $parts[] = __($present ? 'staff_attendance.board.in_at' : 'staff_attendance.board.came_in_at', ['time' => $clock->local($row->checkedInAt)->format('H:i')]);
        }
        if ($row->markedByOffice) {
            $parts[] = __('staff_attendance.board.by_office');
        }

        return implode(' · ', $parts);
    }
}
