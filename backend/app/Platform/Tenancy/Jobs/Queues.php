<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Jobs;

/**
 * The named queues of the database queue driver. The main worker serves WORKER_LIST on the `database` connection;
 * heavy reports run on their own connection (REPORTS_CONNECTION, same jobs table, a longer retry_after) and their
 * own worker (`queue:work reports --queue=reports`), so a long export is never handed to a second worker.
 */
final class Queues
{
    public const string DEFAULT = 'default';

    public const string NOTIFICATIONS = 'notifications';

    /** Heavy exports (RunReportJob): a year's ledger, bulk statements. Served by the reports worker only. */
    public const string REPORTS = 'reports';

    /** The queue connection of REPORTS (config/queue.php): retry_after 600 s, for RunReportJob's 540 s timeout. */
    public const string REPORTS_CONNECTION = 'reports';

    public const string IMPORTS = 'imports';

    /**
     * Value for `queue:work --queue=`, in priority order: a worker empties `notifications` (login codes) before
     * anything else, and `imports` last. `reports` is not on it: see REPORTS_CONNECTION. `php artisan dev` runs both
     * workers (AppServiceProvider).
     */
    public const string WORKER_LIST = self::NOTIFICATIONS.','.self::DEFAULT.','.self::IMPORTS;
}
