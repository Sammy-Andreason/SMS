<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeReminder;
use App\Modules\Fees\ReminderOutcome;
use App\Platform\Identity\SmsSwitch;
use App\Platform\Notifications\DeliveryStatus;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\SelectFilter;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/fees/reminders/log` (design 7.1; C13): every overdue reminder, newest day first, a page at a time (the kit's
 * cursor paging): the day, the student, the step, what was overdue and since when, the guardian, and how it came
 * out, with the SMS's own status beside a sent one (its delivery: queued, sent or failed by the gateway), or, by the
 * app, told in the app or no current guardian (Stage 2 part 3, F7); filtered by outcome. Never the phone or the text
 * (carry 11). fees.reminder.manage (the route).
 */
#[Layout('ui::layouts.school')]
class RemindersLog extends Component
{
    use RequiresPermission, WithDataTable;

    public function mount(): void
    {
        $this->requirePermission(FeesPermission::REMINDER_MANAGE);
    }

    /** @return Builder<FeeReminder> */
    protected function query(): Builder
    {
        return FeeReminder::query()->with('student', 'guardian', 'delivery');
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();

        return [
            Column::date('reminder_date', 'fees.reminders.day')->sortable(),
            Column::make('student', 'fees.reminders.student')->format(fn (FeeReminder $row): string => $row->student->fullName())
                ->link(fn (FeeReminder $row): string => route('fees.students.show', ['school' => $school, 'student' => $row->student_id])),
            Column::make('step', 'fees.reminders.step'),
            Column::make('overdue_amount', 'fees.reminders.overdue')->format(fn (FeeReminder $row): string => $row->overdue_amount->format()),
            Column::date('oldest_due_on', 'fees.reminders.since'),
            Column::make('guardian', 'fees.reminders.guardian')->format(fn (FeeReminder $row): string => $row->guardian->name ?? ''),
            Column::make('outcome', 'fees.reminders.outcome_label')->format(fn (FeeReminder $row): string => $this->outcome($row))
                ->badge(fn (FeeReminder $row): string => match (true) {
                    $row->failedToSend() => 'warn',
                    $row->outcome === ReminderOutcome::Sent, $row->outcome === ReminderOutcome::Notified => 'good',
                    default => 'mute',
                }),
        ];
    }

    /** @return list<SelectFilter> */
    protected function filters(): array
    {
        $outcomes = [];
        foreach (ReminderOutcome::cases() as $outcome) {
            // The outcomes only an SMS run writes, left out while SMS is off.
            if (! SmsSwitch::on() && in_array($outcome, [ReminderOutcome::SkippedCap, ReminderOutcome::SkippedNoPhone], true)) {
                continue;
            }
            $outcomes[$outcome->value] = 'fees.reminders.outcome.'.$outcome->value;
        }

        return [
            // "Failed" finds a gateway's refusal of a sent reminder too (review M6).
            SelectFilter::make('outcome', 'fees.reminders.outcome_label', fn (): array => $outcomes, fn (Builder $query, string $value) => $value === ReminderOutcome::Failed->value
                ? $query->where(fn (Builder $failed) => $failed->where('outcome', $value)
                    ->orWhere(fn (Builder $refused) => $refused->where('outcome', ReminderOutcome::Sent)->whereHas('delivery', fn (Builder $delivery) => $delivery->where('status', DeliveryStatus::Failed))))
                : $query->where('outcome', $value)->when($value === ReminderOutcome::Sent->value, fn (Builder $sent) => $sent->whereDoesntHave('delivery', fn (Builder $delivery) => $delivery->where('status', DeliveryStatus::Failed)))),
        ];
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['reminder_date', 'desc'];
    }

    /** A sent reminder's outcome with its SMS's status (queued, sent, refused); a refusal reads as failed (review M6). */
    private function outcome(FeeReminder $row): string
    {
        $status = $row->outcome === ReminderOutcome::Sent ? $row->delivery?->status : null;
        if ($status === null) {
            return $row->outcome->label();
        }

        return ($status === DeliveryStatus::Failed ? ReminderOutcome::Failed : $row->outcome)->label().' ('.__('fees.reminders.delivery.'.$status->value).')';
    }

    public function render(): View
    {
        return view('fees::livewire.reminders-log', [
            'table' => $this->table(),
            'settingsUrl' => route('fees.reminders', ['school' => app(CurrentSchool::class)->require()]),
        ])->title(__('fees.reminders.log_title'));
    }
}
