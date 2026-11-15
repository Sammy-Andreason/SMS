<?php

declare(strict_types=1);

namespace App\Platform\Reporting\Actions;

use App\Platform\Authorization\SchoolAccess;
use App\Platform\Files\FileStore;
use App\Platform\Identity\Models\User;
use App\Platform\Reporting\Models\ReportRun;
use App\Platform\Reporting\ReportOutput;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Reporting\ReportStatus;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Runs a queued report run (RunReportJob), in the run's school. Idempotent: the run is first claimed, moving it from
 * queued to running in a statement only one worker can win, so a run already claimed, done or failed is left as it
 * is and a second worker stores no second file. The requester must still hold the report's permission in the school
 * (their access is resolved afresh: a role taken away since they asked ends the run). Then the file is rendered
 * (printed by whoever asked), stored and set on the run with its status done, together.
 *
 * A run that throws, or whose requester may no longer export it, is failed, with the error's class (never its
 * message, which may quote the data) and the time; the error is reported to the log. Done and failed are final.
 * abandon() fails a run its job died on (a timeout, a killed worker) while it is still queued or running.
 */
final readonly class RunReport
{
    /** The FileStore module key exports are stored under. */
    public const string FILES_MODULE = 'reports';

    public function __construct(
        private ReportRegistry $reports,
        private ReportOutput $output,
        private FileStore $files,
        private SchoolClock $clock,
        private CurrentSchool $school,
        private SchoolAccess $access,
    ) {}

    public function handle(string $runId): void
    {
        // The claim: one conditional update (the freeze trigger lets status move), so of two workers one wins.
        $claimed = ReportRun::query()->whereKey($runId)->where('status', ReportStatus::Queued)->update(['status' => ReportStatus::Running]);
        if ($claimed !== 1) {
            return;
        }

        $run = ReportRun::query()->findOrFail($runId);

        try {
            $report = $this->reports->get($run->report_key);
            $requester = User::query()->find($run->requested_by_user_id);
            if ($requester === null || ! $this->access->resolve($requester, $this->school->require())->can($report->permission())) {
                throw new AuthorizationException;
            }

            $bytes = $this->output->bytes($report, $run->params, $run->format, $requester->display_name);

            DB::transaction(function () use ($run, $report, $bytes): void {
                $file = $this->files->putGenerated($bytes, self::FILES_MODULE, $run->format->mime(), $this->output->filename($report, $run->format));
                $run->forceFill(['file_id' => $file->id, 'status' => ReportStatus::Done, 'finished_at' => $this->clock->now()])->save();
            });
        } catch (Throwable $e) {
            report($e);
            $this->fail($run, $e);
        }
    }

    /** Fails the run, under a lock, if it is still queued or running: its job died ($e, when the worker has one). */
    public function abandon(string $runId, ?Throwable $e): void
    {
        DB::transaction(function () use ($runId, $e): void {
            $run = ReportRun::query()->whereKey($runId)->lockForUpdate()->first();

            if ($run !== null && $run->status->isPending()) {
                $this->fail($run, $e);
            }
        });
    }

    private function fail(ReportRun $run, ?Throwable $e): void
    {
        $run->forceFill(['status' => ReportStatus::Failed, 'error' => $e === null ? 'unknown' : $e::class, 'finished_at' => $this->clock->now()])->save();
    }
}
