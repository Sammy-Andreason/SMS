<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Jobs;

use App\Platform\Notifications\Models\InboxNotification;
use App\Platform\Tenancy\Jobs\SchoolJob;

/**
 * Daily, in one school (scheduled for every active school, ForEachSchool): deletes the inbox rows older than 90 days
 * (S12; ARCHITECTURE 9.2). The facts they announced live in their own tables.
 */
final class PruneInbox extends SchoolJob
{
    /** The schedule entry's name. */
    public const string SCHEDULE = 'notifications:prune-inbox';

    public const int KEEP_DAYS = 90;

    public function handle(): void
    {
        InboxNotification::query()->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
    }
}
