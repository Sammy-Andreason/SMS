<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\Queries\SetupQueries;
use App\Platform\Database\Transactions;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;

/**
 * Makes the current school's financial year from $startsOn (a first of the month) with its twelve open months, in
 * one transaction (design 3.11); each row is audited as created, and nothing posts (D47). The first year starts in
 * the month Books setup chose (D35); every later year starts the day after the latest ends. A start already
 * covered, or a create that meets another at the no-overlap constraint, is FiscalYearAlreadyMade; a start after a
 * gap is refused as not next.
 *
 * It takes the school's financial-years lock first (SetupQueries::lockFiscalYears), as ResetBooksSetup does, so the
 * two never cross. It checks no permission: EnsureNextFiscalYear calls it from a job. Books setup (B6) checks ledger.setup.manage.
 */
final readonly class CreateFiscalYear
{
    /** A school's latest year is followed by the next while it ends within this many days of today (design 9.1). */
    public const int DAYS_AHEAD = 60;

    private const array RACE_CONSTRAINTS = ['fiscal_years_no_overlap', 'fiscal_years_school_id_name_unique'];

    public function __construct(private CurrentSchool $current) {}

    public function handle(CarbonImmutable $startsOn): FiscalYear
    {
        $school = $this->current->require();
        $start = $startsOn->startOfDay();

        if ($start->day !== 1) {
            throw new FieldError('starts_on', 'ledger.fiscal_year.not_first_of_month');
        }

        try {
            return Transactions::run(function () use ($school, $start): FiscalYear {
                SetupQueries::lockFiscalYears($school->id);
                $latest = FiscalYear::query()->orderByDesc('ends_on')->first();
                if ($latest !== null && ! $start->isSameDay($latest->ends_on->addDay())) {
                    throw $start->lessThanOrEqualTo($latest->ends_on) ? FiscalYearAlreadyMade::notNext() : new FieldError('starts_on', 'ledger.fiscal_year.not_next');
                }

                $end = $start->addYear()->subDay();
                $year = new FiscalYear(['name' => self::name($start, $end), 'starts_on' => $start, 'ends_on' => $end]);
                $year->save();

                for ($first = $start; $first->lessThan($end); $first = $first->addMonth()) {
                    (new FiscalPeriod(['fiscal_year_id' => $year->id, 'starts_on' => $first, 'ends_on' => $first->endOfMonth()->startOfDay()]))->save();
                }

                return $year;
            });
        } catch (QueryException $e) {
            throw Violation::is($e, ...self::RACE_CONSTRAINTS) ? FiscalYearAlreadyMade::overlaps() : $e;
        }
    }

    /**
     * Makes each next year, a year at a time, while the latest ends within DAYS_AHEAD days of $today (the school's
     * local day), so a posting dated today, or soon, never fails for want of a month. With no year yet it does
     * nothing (Books setup makes the first). FiscalYearAlreadyMade when another run made one of them first: the
     * nightly job ends quietly on it, Books setup refuses as already set up.
     */
    public function ensureAhead(CarbonImmutable $today): void
    {
        // Compared as dates: today is the school's local day, a year's end a plain date.
        $horizon = $today->addDays(self::DAYS_AHEAD)->toDateString();
        $latest = FiscalYear::query()->orderByDesc('ends_on')->first();

        while ($latest !== null && $latest->ends_on->toDateString() <= $horizon) {
            $latest = $this->handle($latest->ends_on->addDay());
        }
    }

    /** `2027` for a calendar year; `2027-28` for a year that crosses into the next. */
    private static function name(CarbonImmutable $start, CarbonImmutable $end): string
    {
        return $start->year === $end->year ? (string) $start->year : $start->year.'-'.$end->format('y');
    }
}
