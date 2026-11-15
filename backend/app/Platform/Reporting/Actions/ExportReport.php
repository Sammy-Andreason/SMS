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
use InvalidArgumentException;

/**
 * Exports a report (fees design 8.2): a small one at once, in the request (now), a heavy one as a queued run that
 * RunReportJob writes to a file (queue). Either needs the report's permission on the request's own access, so a job
 * or the console is refused, and writes `reports.exported` (report key, params, format) to the audit log: a heavy
 * one on its run, with the run, in one transaction, so an export of the whole ledger is on record.
 *
 * Params are what the screen chose (a period, a class id, a status) and are written to the audit log and the run, so
 * they must be a few short flat values: at most MAX_PARAMS string keys, each value a string of at most
 * MAX_PARAM_LENGTH characters, an int, a bool or null. Anything else (a list, a nested array, a float, free text) is
 * refused with InvalidArgumentException, so no typed search or personal field reaches the audit log.
 *
 * A second request for the same heavy export (same person, report, params and format) while one is queued or running
 * returns that run, queuing nothing and auditing nothing more.
 */
final readonly class ExportReport
{
    public const string AUDIT_ACTION = 'reports.exported';

    public const int MAX_PARAMS = 20;

    public const int MAX_PARAM_LENGTH = 100;

    public function __construct(private ReportOutput $output, private AuditWriter $audit) {}

    /**
     * The export's bytes, audited.
     *
     * @param  array<array-key, mixed>  $params
     *
     * @throws AuthorizationException without the report's permission
     * @throws InvalidArgumentException for params that are not a few short flat values
     */
    public function now(Report $report, array $params, ReportFormat $format): string
    {
        self::authorize($report);
        $params = self::check($params);

        $bytes = $this->output->bytes($report, $params, $format);
        $this->audit->record(self::AUDIT_ACTION, null, null, self::audited($report, $params, $format));

        return $bytes;
    }

    /**
     * A queued run of the report, audited; RunReportJob is dispatched once it commits.
     *
     * @param  array<array-key, mixed>  $params
     *
     * @throws AuthorizationException without the report's permission, or with nobody signed in
     * @throws InvalidArgumentException for params that are not a few short flat values
     */
    public function queue(Report $report, array $params, ReportFormat $format): ReportRun
    {
        self::authorize($report);
        $params = self::check($params);
        $userId = (string) (Auth::id() ?? throw new AuthorizationException);

        return DB::transaction(function () use ($report, $params, $format, $userId): ReportRun {
            // One request at a time per person, so a double click cannot queue the same export twice.
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['report_runs:'.$userId]);

            $pending = ReportRun::query()
                ->where('requested_by_user_id', $userId)
                ->where('report_key', $report->key())
                ->where('format', $format)
                ->whereIn('status', [ReportStatus::Queued, ReportStatus::Running])
                ->whereRaw('params = ?::jsonb', [json_encode($params, JSON_THROW_ON_ERROR)])
                ->first();
            if ($pending !== null) {
                return $pending;
            }

            $run = ReportRun::query()->create([
                'report_key' => $report->key(),
                'params' => $params,
                'format' => $format,
                'status' => ReportStatus::Queued,
                'requested_by_user_id' => $userId,
            ]);
            $this->audit->record(self::AUDIT_ACTION, $run, null, self::audited($report, $params, $format));
            RunReportJob::dispatch($run->id);

            return $run;
        });
    }

    /**
     * @param  array<array-key, mixed>  $params
     * @return array<string, string|int|bool|null>
     *
     * @throws InvalidArgumentException
     */
    private static function check(array $params): array
    {
        if (count($params) > self::MAX_PARAMS) {
            throw new InvalidArgumentException('A report takes at most '.self::MAX_PARAMS.' params.');
        }

        $checked = [];
        foreach ($params as $key => $value) {
            $flat = is_int($value) || is_bool($value) || $value === null
                || (is_string($value) && mb_strlen($value) <= self::MAX_PARAM_LENGTH);

            if (! is_string($key) || ! $flat) {
                throw new InvalidArgumentException('Report params are named short strings, ints, bools or nulls.');
            }
            $checked[$key] = $value;
        }

        return $checked;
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
