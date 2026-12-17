<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\NeedsAttention;

use App\Modules\Fees\Actions\SettleAwayMonths;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Support\MonthLabels;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\WithDataTable;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/fees/attention/away` (design 4.3, O14; C12, C11 M6): Needs attention, the students re-admitted before they were
 * settled (Queries\NeedsAttention::away()), whose months away are still charged: the day each left, the months away
 * and the month they came back. Settle the months away, with a reason (SettleAwayMonths: their unpaid share cancelled,
 * at once or for the principal). A gap whose return still waits for its re-issue says so and is not offered (phase
 * review I1: re-issue first, on the Re-admitted tab).
 */
#[Layout('ui::layouts.school')]
class Away extends Component
{
    use RequiresPermission, WithDataTable, WorklistTab;

    /** @return Builder<FeeEnrolment> */
    protected function query(): Builder
    {
        return FeeEnrolment::query()->whereIn('id', array_keys($this->awayMonths()))->with('enrolment.student', 'enrolment.schoolClass');
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            self::studentColumn(fn (FeeEnrolment $row): string => $row->enrolment->student->fullName(), fn (FeeEnrolment $row): string => $row->enrolment->student_id),
            Column::make('class', 'fees.attention.class')->format(fn (FeeEnrolment $row): string => $row->enrolment->schoolClass->name ?? ''),
            Column::make('away', 'fees.attention.away_months')->format(fn (FeeEnrolment $row): string => self::months($this->awayMonths()[$row->id] ?? null)),
            Column::make('back', 'fees.attention.back_from')->format(fn (FeeEnrolment $row): string => implode(', ', array_map(fn (array $months): string => MonthLabels::month($months['back']), $this->awayMonths()[$row->id] ?? []))),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('settle_away', 'fees.attention.settle_away')->permission(FeesPermission::CHARGE_ADJUST)
                ->offeredWhen(fn (FeeEnrolment $row): bool => array_any($this->awayMonths()[$row->id] ?? [], fn (array $months): bool => ! $months['reissue_first']))
                ->confirm('fees.attention.settle_away_confirm', reason: true)
                ->warning(fn (FeeEnrolment $row): string => isset($this->awayMonths()[$row->id]) ? (string) __('fees.attention.settle_away_warning', ['away' => self::months($this->awayMonths()[$row->id])]) : '')
                ->handle(function (FeeEnrolment $row, ?string $reason): void {
                    $this->done('fees.attention.away_settled', ['count' => app(SettleAwayMonths::class)->handle($row, (string) $reason)]);
                }),
        ];
    }

    /** @param  list<array{left: CarbonImmutable, from: CarbonImmutable, back: CarbonImmutable, reissue_first: bool}>|null  $aways */
    private static function months(?array $aways): string
    {
        return implode(', ', array_map(fn (array $months): string => MonthLabels::range($months['from'], $months['back']->subMonth())
            .($months['reissue_first'] ? ' ('.__('fees.attention.reissue_first').')' : ''), $aways ?? []));
    }

    public function render(): View
    {
        return $this->worklist('away');
    }
}
