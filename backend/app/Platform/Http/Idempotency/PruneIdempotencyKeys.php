<?php

declare(strict_types=1);

namespace App\Platform\Http\Idempotency;

use App\Platform\Tenancy\Jobs\SchoolJob;

/**
 * Daily, in one school (scheduled for every active school, ForEachSchool): deletes the idempotency keys past their
 * expires_at. A SchoolJob, since the table is a tenant table the school's own context sees.
 */
final class PruneIdempotencyKeys extends SchoolJob
{
    /** The schedule entry's name. */
    public const string SCHEDULE = 'api:prune-idempotency-keys';

    public function handle(): void
    {
        IdempotencyKey::query()->where('expires_at', '<', now())->delete();
    }
}
