<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Reports;

use App\Platform\Http\FieldInput;
use App\Platform\Reporting\Contracts\Report;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * What every ledger report shares (design 8.1): its key, its title (`ledger.reports.<name>.title`) and its
 * permission, ledger.report.view. Each reads only through Queries (no writes, no locks: ReportOutput reads rows() in
 * a read-only snapshot), and checks its params again, since they come from the screen's state.
 */
abstract class LedgerReport implements Report
{
    public const string PERMISSION = 'ledger.report.view';

    public const string KEY = '';

    public function key(): string
    {
        return static::KEY;
    }

    public function title(): string
    {
        return 'ledger.reports.'.substr(static::KEY, strlen('ledger.')).'.title';
    }

    public function permission(): string
    {
        return self::PERMISSION;
    }

    /**
     * The last day of a range ($params['to']): a date the report can read, else today.
     *
     * @param  array<string, mixed>  $params
     */
    public static function to(array $params): CarbonImmutable
    {
        return self::date($params['to'] ?? null) ?? app(SchoolClock::class)->today();
    }

    /**
     * The first day of a range ($params['from']): a date the report can read that is not after $to, else the first
     * day of $to's month.
     *
     * @param  array<string, mixed>  $params
     */
    public static function from(array $params, CarbonImmutable $to): CarbonImmutable
    {
        $from = self::date($params['from'] ?? null);

        return $from !== null && $from->lessThanOrEqualTo($to) ? $from : $to->startOfMonth();
    }

    protected static function date(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && FieldInput::isDate($value) ? CarbonImmutable::parse($value) : null;
    }
}
