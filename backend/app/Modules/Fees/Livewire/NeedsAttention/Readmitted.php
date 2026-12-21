<?php

declare(strict_types=1);

namespace App\Modules\Fees\Livewire\NeedsAttention;

use App\Modules\Fees\Actions\ReissueCancelledMonths;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Queries\LeaverCharges;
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
 * `/fees/attention/readmitted` (design 7.1, 4.3, O14; C11): Needs attention, the re-admitted students whose months were
 * cancelled when they left (Queries\NeedsAttention::readmitted()): the month each came back, and the months away that
 * stay cancelled. Re-issue, with a reason, from the month they came back (ReissueCancelledMonths); the dialog names
 * the months charged again and those that stay cancelled.
 */
#[Layout('ui::layouts.school')]
class Readmitted extends Component
{
    use RequiresPermission, WithDataTable, WorklistTab;

    /** @var array<string, true>|null */
    private ?array $stale = null;

    /** @return Builder<FeeEnrolment> */
    protected function query(): Builder
    {
        return FeeEnrolment::query()->whereIn('id', array_keys($this->readmitted()))->with('enrolment.student', 'enrolment.schoolClass');
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            self::studentColumn(fn (FeeEnrolment $row): string => $row->enrolment->student->fullName(), fn (FeeEnrolment $row): string => $row->enrolment->student_id),
            Column::make('class', 'fees.attention.class')->format(fn (FeeEnrolment $row): string => $row->enrolment->schoolClass->name ?? ''),
            Column::make('back', 'fees.attention.back_from')->format(fn (FeeEnrolment $row): string => isset($this->readmitted()[$row->id]) ? MonthLabels::month($this->readmitted()[$row->id]['back']) : ''),
            // A student who never went (the leaving day was cancelled after the fees were settled for it) has no months
            // away: the row says what happened and what Re-issue does.
            Column::make('away', 'fees.attention.away_months')->format(fn (FeeEnrolment $row): string => isset($this->stale()[$row->enrolment_id])
                ? (string) __('fees.attention.day_cancelled')
                : self::away($this->readmitted()[$row->id] ?? null)),
        ];
    }

    /**
     * The enrolments settled for a leaving day cancelled since, read once for the page.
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
            RowAction::make('reissue', 'fees.attention.reissue')->permission(FeesPermission::CHARGE_ADJUST)
                ->confirm('fees.attention.reissue_confirm', reason: true)
                ->warning(fn (FeeEnrolment $row): string => self::warning($this->readmitted()[$row->id] ?? null))
                ->handle(function (FeeEnrolment $row, ?string $reason): void {
                    $months = $this->readmitted()[$row->id] ?? null;
                    if ($months !== null) {
                        $count = app(ReissueCancelledMonths::class)->handle($row, $months['back'], (string) $reason);
                        $this->done('fees.attention.reissued', ['count' => $count, 'month' => MonthLabels::month($months['back'])]);
                    }
                }),
        ];
    }

    /** @param  array{back: CarbonImmutable, away: CarbonImmutable|null}|null  $months */
    private static function away(?array $months): string
    {
        return $months === null || $months['away'] === null ? '' : MonthLabels::range($months['away'], $months['back']->subMonth());
    }

    /** @param  array{back: CarbonImmutable, away: CarbonImmutable|null}|null  $months */
    private static function warning(?array $months): string
    {
        if ($months === null) {
            return '';
        }
        $back = MonthLabels::month($months['back']);

        return $months['away'] === null
            ? (string) __('fees.attention.reissue_warning', ['month' => $back])
            : (string) __('fees.attention.reissue_warning_away', ['month' => $back, 'away' => self::away($months)]);
    }

    public function render(): View
    {
        return $this->worklist('readmitted');
    }
}
