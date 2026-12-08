<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Reports;

use App\Modules\Ledger\Documents\MonthEndPack;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\PeriodStatus;
use App\Modules\Ledger\Support\LedgerText;
use App\Platform\Authorization\AccessContext;
use App\Platform\Reporting\Contracts\RendersOwnPdf;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;
use InvalidArgumentException;

/**
 * The month-end pack as a report (plan G5, D52; design 8.2: heavy output, so the screens queue it as a report_runs
 * job, audited `reports.exported`): its PDF is Documents\MonthEndPack's, several reports in one file, for what the
 * requester may see (RendersOwnPdf); its rows (the Excel) are the contents alone, no figures: each report, what it
 * covers or why it is left out (a module off). Param `month` (`Y-m`): a month of the school's financial years, else the latest closed month, else
 * today's.
 */
final class MonthEndPackReport extends LedgerReport implements RendersOwnPdf
{
    public const string KEY = 'ledger.month_end_pack';

    public function period(array $params): string
    {
        return LedgerText::month(self::month($params)->starts_on);
    }

    public function columns(): array
    {
        return [
            Column::make('report', 'ledger.pack.report'),
            Column::make('covers', 'ledger.pack.covers'),
        ];
    }

    public function rows(array $params): iterable
    {
        // The contents only, so no report's figures: what the PDF holds follows the requester's access (pdf()).
        foreach (app(MonthEndPack::class)->sections(self::month($params), null) as $section) {
            yield ['report' => $section['title'], 'covers' => $section['left_out'] ?? $section['period']];
        }
    }

    public function pdf(array $params, AccessContext $access, ?string $printedBy): string
    {
        return app(MonthEndPack::class)->render(self::month($params), $access, $printedBy);
    }

    /**
     * The month $params name (`month`, `Y-m`), when the school's books have it; else the latest closed month; else the
     * month today falls in.
     *
     * @param  array<string, mixed>  $params
     */
    public static function month(array $params): FiscalPeriod
    {
        $month = $params['month'] ?? null;
        $named = is_string($month) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1
            ? FiscalPeriod::query()->where('starts_on', "{$month}-01")->first()
            : null;

        return $named
            ?? FiscalPeriod::query()->where('status', PeriodStatus::Closed)->orderByDesc('starts_on')->first()
            ?? FiscalPeriod::query()->where('starts_on', '<=', app(SchoolClock::class)->today()->toDateString())->orderByDesc('starts_on')->first()
            ?? throw new InvalidArgumentException('The school\'s books have no month.');
    }
}
