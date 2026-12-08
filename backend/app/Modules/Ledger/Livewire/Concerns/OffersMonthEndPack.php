<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire\Concerns;

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\PeriodStatus;
use App\Modules\Ledger\Reports\LedgerReport;
use App\Modules\Ledger\Reports\MonthEndPackReport;
use App\Platform\Files\FileStore;
use App\Platform\Reporting\Actions\ExportReport;
use App\Platform\Reporting\Models\ReportRun;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

/**
 * The month-end pack (plan G5, D52) on a Ledger screen (Periods, Reports): requestPack() queues the pack of a closed
 * month as a report_runs job (ExportReport::queue, audited `reports.exported`), for whoever holds ledger.report.view;
 * the screen then polls until it is ready and offers Download (downloadPack(): a fresh signed link), or says it
 * failed. packState() is what `<x-ledger::month-end-pack>` shows.
 */
trait OffersMonthEndPack
{
    /** The pack run this screen queued, set only by requestPack(). */
    #[Locked]
    public ?string $packRunId = null;

    abstract protected function may(string $permission): bool;

    public function requestPack(string $periodId): void
    {
        abort_unless($this->may(LedgerReport::PERMISSION), 403);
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
        abort_unless($this->may(LedgerReport::PERMISSION), 403);
        $file = $this->packRun()->file ?? abort(404);

        $this->redirect(app(FileStore::class)->temporaryUrl($file));
    }

    /**
     * What the pack's panel shows: nothing without ledger.report.view; else the closed months it may be made for
     * (id => "March 2026", latest first) and the queued run's status.
     *
     * @return array{months: array<string, string>, status: string|null}|null
     */
    protected function packState(): ?array
    {
        if (! $this->may(LedgerReport::PERMISSION)) {
            return null;
        }

        $months = [];
        foreach (FiscalPeriod::query()->where('status', PeriodStatus::Closed)->orderByDesc('starts_on')->get() as $month) {
            $months[$month->id] = $month->starts_on->translatedFormat('F Y');
        }

        return ['months' => $months, 'status' => $this->packRun()?->status->value];
    }

    /** The pack run this screen queued, if it is the signed-in user's. */
    private function packRun(): ?ReportRun
    {
        return $this->packRunId === null ? null : ReportRun::query()
            ->whereKey($this->packRunId)
            ->where('requested_by_user_id', (string) Auth::id())
            ->first();
    }
}
