<?php

declare(strict_types=1);

namespace App\Platform\Reporting\Actions;

use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Reporting\Contracts\Report;
use App\Platform\Reporting\Jobs\RunReportJob;
use App\Platform\Reporting\Models\ReportRun;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportOutput;
use App\Platform\Reporting\ReportStatus;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Exports a report (fees design 8.2): a small one at once, in the request (now), a heavy one as a queued run that
 * RunReportJob writes to a file (queue). Either needs the report's permission on the request's own access, so a job
 * or the console is refused, and writes `reports.exported` (report key, params, format) to the audit log: a heavy
 * one on its run, with the run, in one transaction, so an export of the whole ledger is on record.
 */
final readonly class ExportReport
{
    public const string AUDIT_ACTION = 'reports.exported';

    public function __construct(private ReportOutput $output, private AuditWriter $audit) {}

    /**
     * The export's bytes, audited.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws AuthorizationException without the report's permission
     */
    public function now(Report $report, array $params, ReportFormat $format): string
    {
        self::authorize($report);

        $bytes = $this->output->bytes($report, $params, $format);
        $this->audit->record(self::AUDIT_ACTION, null, null, self::audited($report, $params, $format));

        return $bytes;
    }

    /**
     * A queued run of the report, audited; RunReportJob is dispatched once it commits.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws AuthorizationException without the report's permission, or with nobody signed in
     */
    public function queue(Report $report, array $params, ReportFormat $format): ReportRun
    {
        self::authorize($report);
        $userId = Auth::id() ?? throw new AuthorizationException;

        return DB::transaction(function () use ($report, $params, $format, $userId): ReportRun {
            $run = ReportRun::query()->create([
                'report_key' => $report->key(),
                'params' => $params,
                'format' => $format,
                'status' => ReportStatus::Queued,
                'requested_by_user_id' => (string) $userId,
            ]);
            $this->audit->record(self::AUDIT_ACTION, $run, null, self::audited($report, $params, $format));
            RunReportJob::dispatch($run->id);

            return $run;
        });
    }

    private static function authorize(Report $report): void
    {
        if (! AccessContext::currentCan($report->permission())) {
            throw new AuthorizationException;
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function audited(Report $report, array $params, ReportFormat $format): array
    {
        return ['report' => $report->key(), 'params' => $params, 'format' => $format->value];
    }
}
