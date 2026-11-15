<?php

declare(strict_types=1);

namespace App\Platform\Reporting;

/**
 * Where a queued report run is: queued by ExportReport, running once RunReport has claimed it, then done (with its
 * file) or failed (with its error). Done and failed are final: RunReport claims a queued run only.
 */
enum ReportStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';

    public function isPending(): bool
    {
        return $this === self::Queued || $this === self::Running;
    }
}
