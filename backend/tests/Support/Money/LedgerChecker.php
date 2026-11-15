<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Queries\ConstraintMode;
use App\Modules\Ledger\Verify\LedgerVerifier;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Modules\FixturePosting\FixtureDocument;

/**
 * The checker after every step of the money property harness (design 10.2): the same LedgerVerifier as ledger:verify
 * (for $month, or the whole school), after the deferred checks a commit would run. The properties of 10.2 that apply
 * to what exists: 1 (debits equal credits, every journal balances), 2 (Fees receivable per student equals what the
 * fixture's subledger says is owed: FixtureSubledger, run by the verifier as a module's SubledgerChecks), 5 (the
 * journals per document and event are the run's expected ones, and no other), 6 (no gap in journal numbers), 7 (no
 * journal posted into a month closed at the time); 8 (a replay changes nothing) is MoneyProperty's. 3 and 4
 * (advance, payables) arrive with the Actions that post them.
 */
final class LedgerChecker
{
    /** @return list<string> */
    public static function problems(MoneyProperty $run, ?FiscalPeriod $month = null): array
    {
        try {
            ConstraintMode::check(all: true);
        } catch (QueryException $e) {
            return ['A deferred check fails: '.$e->getMessage()];
        }

        $problems = app(LedgerVerifier::class)->run($month)->lines();

        $posted = [];
        foreach (DB::select('select source_id, source_event, count(*) as journals from journals where source_type = ? group by source_id, source_event', [FixtureDocument::SOURCE_TYPE]) as $row) {
            /** @var object{source_id: string, source_event: string, journals: int} $row */
            $posted["{$row->source_id} {$row->source_event}"] = $row->journals;
        }
        ksort($posted);
        $expected = $run->expectedJournals;
        ksort($expected);
        if ($posted !== $expected) {
            $problems[] = 'The journals per document and event are '.json_encode($posted).', not '.json_encode($expected).'.';
        }

        return $problems;
    }
}
