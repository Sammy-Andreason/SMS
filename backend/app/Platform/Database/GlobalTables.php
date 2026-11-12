<?php

declare(strict_types=1);

namespace App\Platform\Database;

/**
 * Tables with no school_id and no row-level security. Everything else is a tenant table.
 */
final class GlobalTables
{
    public const array ALL = [
        'schools',
        'users',
        'user_identifiers',
        'login_codes',
        'personal_access_tokens',
        'device_tokens',
        'jobs',
        'job_batches',
        'failed_jobs',
        'cache',
        'cache_locks',
        'sessions',
        'migrations',
        'platform_audit_events',
    ];
}
