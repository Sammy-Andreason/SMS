<?php

declare(strict_types=1);

namespace Tests\Fixtures\Jobs;

use App\Platform\Audit\AuditWriter;
use App\Platform\Tenancy\Jobs\SchoolJob;

/** Test-only: records one audit event from inside a queued job. */
final class WritesAuditJob extends SchoolJob
{
    public function handle(AuditWriter $writer): void
    {
        $writer->record('probe.ran');
    }
}
