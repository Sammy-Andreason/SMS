<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Jobs;

/** The named queues of the database queue driver. A worker serves all three. */
final class Queues
{
    public const string DEFAULT = 'default';

    public const string NOTIFICATIONS = 'notifications';

    public const string IMPORTS = 'imports';

    /**
     * Value for `queue:work --queue=`, in priority order: a worker empties `notifications` (login codes) before
     * anything else, and `imports` last. `php artisan dev` runs its worker with this list (AppServiceProvider).
     */
    public const string WORKER_LIST = self::NOTIFICATIONS.','.self::DEFAULT.','.self::IMPORTS;
}
