<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Verify\LedgerVerifier;
use App\Platform\Database\ConstraintMode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The checker after every step of the money property harness (design 10.2): the same LedgerVerifier as ledger:verify
 * (for $month, or the whole school), after the deferred checks a commit would run. The properties of 10.2 that apply
 * to what exists: 1 (debits equal credits, every journal balances), 2 (Fees receivable per student equals what the
 * fixture's subledger says is owed: FixtureSubledger, run by the verifier as a module's SubledgerChecks), 5 (the
 * journals per source type, document and event are the run's expected ones, and no other), 6 (no gap in journal numbers), 7 (no
 * journal posted into a month closed at the time); 3 (Fees received in advance per student equals their unallocated
 * payment money: Fees' own check, run by the verifier, C7a); 8 (a replay changes nothing) is MoneyProperty's. 4
 * (payables) arrives with the Actions that post it.
 */
final class LedgerChecker
{
    /** Twelve months at the template's Nu. 14,000. */
    private const int YEAR_OF_TUITION = 16_800_000;

    /** @return list<string> */
    public static function problems(MoneyProperty $run, ?FiscalPeriod $month = null): array
    {
        try {
            ConstraintMode::checkAll();
        } catch (QueryException $e) {
            return ['A deferred check fails: '.$e->getMessage()];
        }

        $problems = app(LedgerVerifier::class)->run($month)->lines();

        // Every journal of the school, of any source type: one an operation did not expect (a module posting on the
        // side) is a finding too.
        $posted = [];
        foreach (DB::select('select source_type, source_id, source_event, count(*) as journals from journals group by source_type, source_id, source_event') as $row) {
            /** @var object{source_type: string, source_id: string, source_event: string, journals: int} $row */
            $posted["{$row->source_type} {$row->source_id} {$row->source_event}"] = $row->journals;
        }
        ksort($posted);
        $expected = $run->expectedJournals;
        ksort($expected);
        if ($posted !== $expected) {
            $problems[] = 'The journals per document and event are '.json_encode($posted).', not '.json_encode($expected).'.';
        }

        return [...$problems, ...self::chargeProblems()];
    }

    /**
     * The fee charges, checked on their own (not from the journals): no month of an enrolment and head charged twice
     * by a charge that covers months (of any source), at most one generated once charge per enrolment and head (a
     * charge added by hand is the office's own and may repeat a head), and no enrolment's tuition above the year's
     * twelve months at the template's price.
     *
     * @return list<string>
     */
    private static function chargeProblems(): array
    {
        $problems = [];
        $months = [];
        $once = [];
        $tuition = [];
        foreach (FeeCharge::query()->with('head:id,code')->get() as $charge) {
            $key = "{$charge->enrolment_id} {$charge->head->code}";
            if ($charge->covers_from === null || $charge->covers_to === null || ($charge->months === null && $charge->source === ChargeSource::Schedule)) {
                $once[$key] = ($once[$key] ?? 0) + ($charge->source === ChargeSource::Schedule ? 1 : 0);
            } else {
                for ($month = $charge->covers_from; $month->lte($charge->covers_to); $month = $month->addMonth()) {
                    $months[$key][$month->format('Y-m')] = ($months[$key][$month->format('Y-m')] ?? 0) + 1;
                }
            }
            if ($charge->head->code === 'TUI') {
                $tuition[$charge->enrolment_id] = ($tuition[$charge->enrolment_id] ?? 0) + $charge->amount->chhetrum;
            }
        }
        foreach ($months as $key => $counts) {
            foreach ($counts as $month => $count) {
                if ($count > 1) {
                    $problems[] = "{$key} is charged {$count} times for {$month}.";
                }
            }
        }
        foreach ($once as $key => $count) {
            if ($count > 1) {
                $problems[] = "{$key} has {$count} once charges.";
            }
        }
        foreach ($tuition as $enrolmentId => $chhetrum) {
            if ($chhetrum > self::YEAR_OF_TUITION) {
                $problems[] = "Enrolment {$enrolmentId} is charged {$chhetrum} of tuition, more than a year's.";
            }
        }

        return $problems;
    }
}
