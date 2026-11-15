<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Platform\Database\Transactions;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;

/**
 * Makes the current school's financial year starting on $startsOn, with its twelve monthly periods, all open, in
 * one transaction (design 3.11). Auditable writes `ledger.fiscal_year.created` and a `ledger.period.created` for
 * each month. Nothing posts (D47).
 *
 * The start must be a first of the month (`starts_on`, `ledger.fiscal_year.not_first_of_month`). The first year
 * may start in any month, the one chosen in Books setup (D35: January by default); every later year starts the
 * day after the latest one ends (`starts_on`, `ledger.fiscal_year.not_next`), so years never leave a gap. Two
 * creates at once meet at the no-overlap constraint (or the unique name), and the second is refused
 * (`starts_on`, `ledger.fiscal_year.overlaps`).
 *
 * It checks no permission: EnsureNextFiscalYear calls it from a job, where nobody is signed in. The screen that
 * lets a person make the first year (Books setup, B6) checks `ledger.setup.manage`.
 */
final readonly class CreateFiscalYear
{
    private const array RACE_CONSTRAINTS = ['fiscal_years_no_overlap', 'fiscal_years_school_id_name_unique'];

    public function __construct(private CurrentSchool $current) {}

    public function handle(CarbonImmutable $startsOn): FiscalYear
    {
        $this->current->require();
        $start = $startsOn->startOfDay();

        if ($start->day !== 1) {
            throw new FieldError('starts_on', 'ledger.fiscal_year.not_first_of_month');
        }

        try {
            return Transactions::run(function () use ($start): FiscalYear {
                $latest = FiscalYear::query()->orderByDesc('ends_on')->first();
                if ($latest !== null && ! $start->isSameDay($latest->ends_on->addDay())) {
                    throw new FieldError('starts_on', 'ledger.fiscal_year.not_next');
                }

                $end = $start->addYear()->subDay();
                $year = new FiscalYear(['name' => self::name($start, $end), 'starts_on' => $start, 'ends_on' => $end]);
                $year->save();

                for ($month = 0; $month < 12; $month++) {
                    $first = $start->addMonthsNoOverflow($month);
                    (new FiscalPeriod([
                        'fiscal_year_id' => $year->id,
                        'starts_on' => $first,
                        'ends_on' => $first->endOfMonth()->startOfDay(),
                    ]))->save();
                }

                return $year;
            });
        } catch (QueryException $e) {
            throw Violation::is($e, ...self::RACE_CONSTRAINTS) ? new FieldError('starts_on', 'ledger.fiscal_year.overlaps') : $e;
        }
    }

    /** `2027` for a calendar year; `2027-28` for a year that crosses into the next. */
    private static function name(CarbonImmutable $start, CarbonImmutable $end): string
    {
        return $start->year === $end->year ? (string) $start->year : $start->year.'-'.$end->format('y');
    }
}
