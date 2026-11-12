<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Jobs;

/** The named queues of the database queue driver. A worker serves all three. */
final class Queues
{
    public const string DEFAULT = 'default';

    public const string NOTIFICATIONS = 'notifications';

    public const string IMPORTS = 'imports';

    /** Value for `queue:work --queue=`. */
    public const string WORKER_LIST = self::DEFAULT.','.self::NOTIFICATIONS.','.self::IMPORTS;
}
