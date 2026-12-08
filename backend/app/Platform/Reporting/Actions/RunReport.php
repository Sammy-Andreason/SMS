<?php

declare(strict_types=1);

namespace App\Platform\Reporting\Actions;

use App\Platform\Authorization\SchoolAccess;
use App\Platform\Database\ScrubbedFailure;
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
 * message, which may quote the data) and the time; the error is reported to the log. Done and failed are final:
 * finishing a run, either way, locks it and writes only while it is still queued or running, so a run abandoned
 * under its worker (its job's failed() fired while the worker was still rendering) stays failed, and the worker
 * stores no file and finishes quietly. abandon() fails a run its job died on (a timeout, a killed worker).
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
            $access = $requester === null ? null : $this->access->resolve($requester, $this->school->require());
            if ($requester === null || $access === null || ! $access->can($report->permission())) {
                throw new AuthorizationException;
            }

            // The requester's access goes with it: a report that draws its own PDF (the month-end pack) holds what they may see.
            $bytes = $this->output->bytes($report, $run->params, $run->format, $requester->display_name, $access);

            DB::transaction(function () use ($runId, $report, $bytes): void {
                $locked = $this->lockPending($runId);
                if ($locked === null) {
                    return; // abandoned while this worker rendered it (its job's failed() fired): nothing is stored
                }

                $file = $this->files->putGenerated($bytes, self::FILES_MODULE, $locked->format->mime(), $this->output->filename($report, $locked->format));
                $locked->forceFill(['file_id' => $file->id, 'status' => ReportStatus::Done, 'finished_at' => $this->clock->now()])->save();
            });
        } catch (Throwable $e) {
            report(ScrubbedFailure::of("Report run [{$runId}]", $e));
            $this->abandon($runId, $e);
        }
    }

    /** Fails the run, under a lock, if it is still queued or running: its job died ($e, when the worker has one). */
    public function abandon(string $runId, ?Throwable $e): void
    {
        DB::transaction(function () use ($runId, $e): void {
            $this->lockPending($runId)
                ?->forceFill(['status' => ReportStatus::Failed, 'error' => $e === null ? 'unknown' : $e::class, 'finished_at' => $this->clock->now()])
                ->save();
        });
    }

    /** The run, locked for this transaction, while it is still queued or running; null once it has finished. */
    private function lockPending(string $runId): ?ReportRun
    {
        $run = ReportRun::query()->whereKey($runId)->lockForUpdate()->first();

        return $run !== null && $run->status->isPending() ? $run : null;
    }
}
