<?php

declare(strict_types=1);

namespace App\Modules\Fees\Reports;

use App\Modules\Fees\FeesPermission;
use App\Platform\Reporting\Contracts\Report;

/**
 * What every fee report of design 8.1 shares (C14): its key and its permission, fees.report.view. Each report reads
 * only through Queries (no writes, no locks: ReportOutput reads rows() in a read-only snapshot).
 */
abstract class FeeReport implements Report
{
    public const string KEY = '';

    public function key(): string
    {
        return static::KEY;
    }

    public function title(): string
    {
        return 'fees.reports.'.substr(static::KEY, strlen('fees.')).'.title';
    }

    public function permission(): string
    {
        return FeesPermission::REPORT_VIEW;
    }
}
