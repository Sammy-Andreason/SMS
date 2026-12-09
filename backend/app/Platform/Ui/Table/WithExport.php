<?php

declare(strict_types=1);

namespace App\Platform\Ui\Table;

use App\Platform\Files\FileStore;
use App\Platform\Reporting\Actions\ExportReport;
use App\Platform\Reporting\Contracts\Report;
use App\Platform\Reporting\Models\ReportRun;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportOutput;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Export button of a kit table screen (fees design 8.2), beside WithDataTable and RequiresPermission. The screen
 * names its report() and the reportParams() its filters choose, and passes exportState() to
 * `<x-ui::export-button :export="..."/>` (table-screen does, given `export`).
 *
 * export('xlsx'|'pdf') needs the report's permission (403 otherwise). A small export is made in the request and
 * downloads at once. One the screen marks heavy (exportIsHeavy) becomes a queued run (report_runs): the button then
 * polls until the run's file is ready and offers Download, or says it failed. downloadExport() mints a short-lived
 * signed link when it is clicked and redirects to it, so a page left open never holds a stale one. Every export is
 * audited (ExportReport).
 */
trait WithExport
{
    /** The heavy run this screen queued, set only by export(). */
    #[Locked]
    public ?string $exportRunId = null;

    /** This request's report() (private, so never sent to the client). */
    private ?Report $exportReport = null;

    abstract protected function may(string $permission): bool;

    abstract protected function report(): Report;

    /** @return array<string, mixed> the params the screen's state chooses (a period, a class) */
    protected function reportParams(): array
    {
        return [];
    }

    /**
     * Whether this export is too big for a web request: a year's ledger, bulk statements.
     *
     * @param  array<string, mixed>  $params
     */
    protected function exportIsHeavy(ReportFormat $format, array $params): bool
    {
        return false;
    }

    public function export(string $format): ?StreamedResponse
    {
        $chosen = ReportFormat::tryFrom($format) ?? abort(404);
        $report = $this->exportReport();
        abort_unless($this->may($report->permission()), 403);
        $params = $this->reportParams();

        try {
            if ($this->exportIsHeavy($chosen, $params)) {
                $this->exportRunId = app(ExportReport::class)->queue($report, $params, $chosen)->id;

                return null;
            }

            $bytes = app(ExportReport::class)->now($report, $params, $chosen);
        } catch (AuthorizationException) {
            abort(403);
        }

        return response()->streamDownload(function () use ($bytes): void {
            echo $bytes;
        }, app(ReportOutput::class)->filename($report, $chosen), ['Content-Type' => $chosen->mime()]);
    }

    /** Redirects to a fresh signed link to the heavy run's file; 404 until it has one. */
    public function downloadExport(): void
    {
        abort_unless($this->may($this->exportReport()->permission()), 403);
        $file = $this->exportRun()->file ?? abort(404);

        $this->redirect(app(FileStore::class)->temporaryUrl($file));
    }

    /**
     * What the Export button shows: nothing without the report's permission; else the formats, and the heavy run's
     * state (pending, done, or failed).
     *
     * @return array{formats: array<string, string>, status: string|null, stale: bool}|null formats: value => label; stale: waited too long
     */
    protected function exportState(): ?array
    {
        if (! $this->may($this->exportReport()->permission())) {
            return null;
        }

        $run = $this->exportRun();

        $formats = [];
        foreach (ReportFormat::cases() as $format) {
            $formats[$format->value] = $format->label();
        }

        return [
            'formats' => $formats,
            'status' => $run?->status->value,
            'stale' => $run?->waitedTooLong() ?? false,
        ];
    }

    private function exportReport(): Report
    {
        return $this->exportReport ??= $this->report();
    }

    /** The heavy run this screen queued, if it is the signed-in user's. */
    private function exportRun(): ?ReportRun
    {
        return $this->exportRunId === null ? null : ReportRun::query()
            ->whereKey($this->exportRunId)
            ->where('requested_by_user_id', (string) Auth::id())
            ->first();
    }
}
