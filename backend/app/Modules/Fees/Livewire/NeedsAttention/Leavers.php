<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\NeedsAttention;

use App\Modules\Fees\Actions\SettleLeaver;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Queries\LeaverCharges;
use App\Modules\Fees\Support\MonthLabels;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/fees/attention` (design 7.1, 4.3; C11): Needs attention, the leavers to settle: the fee enrolments of students
 * who left with unpaid charges for months after the month they are charged through (the month they left, or the end of
 * its half-year: pilot plan F3.1, shown beside the leaving day) (Queries\NeedsAttention::leavers()). Settle, with a
 * reason (SettleLeaver: the unpaid later months cancelled, at once or for the principal; months paid stay).
 */
#[Layout('ui::layouts.school')]
class Leavers extends Component
{
    use RequiresPermission, WithDataTable, WorklistTab;

    /** @var array<string, true>|null */
    private ?array $stale = null;

    /** @return Builder<FeeEnrolment> */
    protected function query(): Builder
    {
        return FeeEnrolment::query()->whereIn('id', $this->leavers())->with('enrolment.student', 'enrolment.schoolClass');
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            self::studentColumn(fn (FeeEnrolment $row): string => $row->enrolment->student->fullName(), fn (FeeEnrolment $row): string => $row->enrolment->student_id),
            Column::make('class', 'fees.attention.class')->format(fn (FeeEnrolment $row): string => $row->enrolment->schoolClass->name ?? ''),
            // A day recorded in advance says so: the student still attends until then. A day changed after the fees
            // were settled for it says what to do: Settle puts the old day's months back, then settles for this one.
            Column::make('left', 'fees.attention.left_on')->format(fn (FeeEnrolment $row): string => trim(($row->enrolment->leaving_on !== null
                ? (string) __('fees.attention.leaving_on', ['day' => $row->enrolment->leaving_on->translatedFormat(Column::DATE_FORMAT)])
                : ($row->enrolment->left_on?->translatedFormat(Column::DATE_FORMAT) ?? ''))
                .(isset($this->stale()[$row->enrolment_id]) ? '. '.__('fees.attention.day_changed') : ''))),
            // The day the months kept end (pilot plan F3.1): the leaving day, or the end of its half-year.
            Column::make('through', 'fees.attention.charged_through')->format(fn (FeeEnrolment $row): string => ($through = LeaverCharges::chargedThrough($row->enrolment)) === null ? '' : MonthLabels::month($through)),
        ];
    }

    /**
     * The enrolments settled for a leaving day changed since, read once for the page.
     *
     * @return array<string, true>
     */
    private function stale(): array
    {
        return $this->stale ??= LeaverCharges::staleEnrolments();
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('settle', 'fees.attention.settle')->permission(FeesPermission::CHARGE_ADJUST)
                ->confirm('fees.attention.settle_confirm', reason: true)->warning(fn (): string => (string) __('fees.attention.settle_warning'))
                ->handle(fn (FeeEnrolment $row, ?string $reason) => $this->done('fees.attention.settled', ['count' => app(SettleLeaver::class)->handle($row, (string) $reason)])),
        ];
    }

    public function render(): View
    {
        return $this->worklist('leavers');
    }
}
