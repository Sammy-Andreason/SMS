<?php

declare(strict_types=1);

namespace App\Platform\Identity\Jobs;

use App\Platform\Identity\Models\LoginCode;
use App\Platform\Tenancy\Jobs\PlatformJob;

/**
 * Deletes login codes older than a day. A code lives ten minutes; the row is kept a day so a problem can be
 * looked into, and then it is only clutter in a table every sign-in reads. Scheduled daily (routes/console.php).
 * Sanctum tokens are not pruned: by owner decision (2026-11-13, ARCHITECTURE 11) they do not expire.
 */
final class PruneLoginCodes extends PlatformJob
{
    public function handle(): void
    {
        LoginCode::query()->where('created_at', '<', now()->subDay())->delete();
    }
}
