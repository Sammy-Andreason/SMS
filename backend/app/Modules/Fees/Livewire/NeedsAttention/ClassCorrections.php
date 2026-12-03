<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\NeedsAttention;

use App\Modules\Fees\Actions\AcceptClassPrice;
use App\Modules\Fees\Actions\CorrectClassPrice;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Queries\NeedsAttention as Worklist;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/fees/attention/class` (design 7.1, 4.3, O9; C11): Needs attention, the charges priced for a class other than the
 * student's now (Queries\NeedsAttention::classCorrections()). Each has two answers, with a reason: Accept as charged
 * (AcceptClassPrice), or Correct the price (CorrectClassPrice: the difference for the months not yet past, a charge
 * when the class now is dearer, a cancellation, at once or for the principal, when it is cheaper).
 */
#[Layout('ui::layouts.school')]
class ClassCorrections extends Component
{
    use RequiresPermission, WithDataTable, WorklistTab;

    /** @return Builder<FeeCharge> */
    protected function query(): Builder
    {
        return Worklist::classCorrections()->with('enrolment.student', 'enrolment.schoolClass', 'scheduleLine.schoolClass');
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            self::studentColumn(fn (FeeCharge $row): string => $row->enrolment->student->fullName(), fn (FeeCharge $row): string => $row->student_id),
            Column::make('description', 'fees.attention.charge'),
            Column::make('priced', 'fees.attention.priced_for')->format(fn (FeeCharge $row): string => $row->scheduleLine->schoolClass->name ?? ''),
            Column::make('class', 'fees.attention.class_now')->format(fn (FeeCharge $row): string => $row->enrolment->schoolClass->name ?? ''),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('accept', 'fees.attention.accept')->permission(FeesPermission::CHARGE_ADJUST)
                ->confirm('fees.attention.accept_confirm', reason: true)
                ->handle(function (FeeCharge $row, ?string $reason): void {
                    app(AcceptClassPrice::class)->handle($row, (string) $reason);
                    $this->done('fees.attention.accepted', ['charge' => $row->description]);
                }),
            RowAction::make('correct', 'fees.attention.correct')->permission(FeesPermission::CHARGE_ADJUST)
                ->confirm('fees.attention.correct_confirm', reason: true)->warning(fn (FeeCharge $row): string => (string) __('fees.attention.correct_warning')
                    // C11 re-review Q3: a correction after a dearer one cancels on the charge itself (usually part paid
                    // or past its issue month), so it usually waits for the principal.
                    .(AcceptClassPrice::hasDearerCorrection($row) ? ' '.__('fees.attention.correct_undo_warning') : ''))
                ->handle(function (FeeCharge $row, ?string $reason): void {
                    app(CorrectClassPrice::class)->handle($row, (string) $reason);
                    $this->done('fees.attention.corrected', ['charge' => $row->description]);
                }),
        ];
    }

    public function render(): View
    {
        return $this->worklist('class');
    }
}
