<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Jobs;

/** The named queues of the database queue driver. A worker serves all four. */
final class Queues
{
    public const string DEFAULT = 'default';

    public const string NOTIFICATIONS = 'notifications';

    /** Heavy exports (RunReportJob): a year's ledger, bulk statements. */
    public const string REPORTS = 'reports';

    public const string IMPORTS = 'imports';

    /**
     * Value for `queue:work --queue=`, in priority order: a worker empties `notifications` (login codes) before
     * anything else, then `default`, `reports`, and `imports` last. `php artisan dev` runs its worker with this list
     * (AppServiceProvider).
     */
    public const string WORKER_LIST = self::NOTIFICATIONS.','.self::DEFAULT.','.self::REPORTS.','.self::IMPORTS;
}
