<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\NeedsAttention;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeReminder;
use App\Modules\Fees\Queries\NeedsAttention as Worklist;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/fees/attention/cap` (design 7.1, 9.2, D31; C13): Needs attention, the reminder runs the school's SMS cap stopped
 * this month with none sent since (Queries\NeedsAttention::capStopped()): the day, the student it stopped at, and
 * the one action, the reminders log (for whoever may open it, fees.reminder.manage). The cap is the platform
 * owner's to raise; the accountant is told.
 */
#[Layout('ui::layouts.school')]
class CapStopped extends Component
{
    use RequiresPermission, WithDataTable, WorklistTab;

    /** @return Builder<FeeReminder> */
    protected function query(): Builder
    {
        return Worklist::capStopped()->with('student');
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $log = $this->may(FeesPermission::REMINDER_MANAGE) ? route('fees.reminders.log', ['school' => app(CurrentSchool::class)->require()]) : null;
        $columns = [
            Column::date('reminder_date', 'fees.attention.cap_day')->sortable(),
            self::studentColumn(fn (FeeReminder $row): string => $row->student->fullName(), fn (FeeReminder $row): string => $row->student_id),
            Column::make('overdue_amount', 'fees.reminders.overdue')->format(fn (FeeReminder $row): string => $row->overdue_amount->format()),
        ];
        if ($log !== null) {
            $columns[] = Column::make('log', 'fees.attention.cap_log')->format(fn (): string => (string) __('fees.attention.cap_log_link'))->link(fn (): string => $log);
        }

        return $columns;
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['reminder_date', 'desc'];
    }

    public function render(): View
    {
        return $this->worklist('cap');
    }
}
