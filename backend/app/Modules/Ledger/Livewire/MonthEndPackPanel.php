<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire;

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\PeriodStatus;
use App\Modules\Ledger\Reports\LedgerReport;
use App\Modules\Ledger\Reports\MonthEndPackReport;
use App\Modules\Ledger\Support\LedgerText;
use App\Platform\Files\FileStore;
use App\Platform\Reporting\Actions\ExportReport;
use App\Platform\Reporting\Models\ReportRun;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The month-end pack panel (plan G5, D52; Phase G fix wave A), its own small component on the Periods and Reports
 * screens so that its poll re-renders only itself (never the Periods checklist): each closed month, latest first, with
 * a button that queues its pack (requestPack(): a report_runs job through ExportReport::queue, audited
 * `reports.exported`), for whoever holds ledger.report.view; while the pack is prepared the panel polls every two
 * seconds, then offers Download (downloadPack(): a fresh signed link) or says it failed. A month id that is not one
 * (a stale or tampered call) is refused in words under the panel; a month that is not closed, with 403. The Periods
 * screen tells it when a month is closed or reopened (MONTHS_CHANGED), so its list of closed months follows.
 */
class MonthEndPackPanel extends Component
{
    use RequiresPermission;

    /** The event the Periods screen dispatches after a close or a reopen. */
    public const string MONTHS_CHANGED = 'ledger-months-changed';

    /** The pack run this panel queued, set only by requestPack(). */
    #[Locked]
    public ?string $packRunId = null;

    public function mount(): void
    {
        $this->requirePermission(LedgerReport::PERMISSION);
    }

    public function requestPack(string $periodId): void
    {
        $this->requirePermission(LedgerReport::PERMISSION);
        $this->resetErrorBag();
        if (! Str::isUuid($periodId)) {
            $this->addError('pack', __('ledger.pack.month_invalid'));

            return;
        }
        $month = FiscalPeriod::query()->whereKey($periodId)->first();
        abort_unless($month?->status === PeriodStatus::Closed, 403);

        try {
            $this->packRunId = app(ExportReport::class)->queue(app(ReportRegistry::class)->get(MonthEndPackReport::KEY), ['month' => $month->starts_on->format('Y-m')], ReportFormat::Pdf)->id;
        } catch (AuthorizationException) {
            abort(403);
        }
    }

    public function downloadPack(): void
    {
        $this->requirePermission(LedgerReport::PERMISSION);
        $file = $this->packRun()->file ?? abort(404);

        $this->redirect(app(FileStore::class)->temporaryUrl($file));
    }

    /** A month was closed or reopened on the Periods screen: rendering again lists the closed months afresh. */
    #[On(self::MONTHS_CHANGED)]
    public function monthsChanged(): void {}

    public function render(): View
    {
        $this->requirePermission(LedgerReport::PERMISSION);
        $months = [];
        foreach (FiscalPeriod::query()->where('status', PeriodStatus::Closed)->orderByDesc('starts_on')->get() as $month) {
            $months[$month->id] = LedgerText::month($month->starts_on);
        }

        $run = $this->packRun();

        return view('ledger::livewire.month-end-pack-panel', ['months' => $months, 'status' => $run?->status->value, 'stale' => $run?->waitedTooLong() ?? false]);
    }

    /** The pack run this panel queued, if it is the signed-in user's. */
    private function packRun(): ?ReportRun
    {
        return $this->packRunId === null ? null : ReportRun::query()
            ->whereKey($this->packRunId)
            ->where('requested_by_user_id', (string) Auth::id())
            ->first();
    }
}
