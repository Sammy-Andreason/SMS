<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Verify;

use App\Modules\Ledger\Contracts\Finding;
use App\Modules\Ledger\Contracts\SubledgerChecks;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Queries\VerifyQueries;
use App\Platform\Money\Money;
use Illuminate\Contracts\Container\Container;

/**
 * ledger:verify (design 5.1, 10.2): checks the current school's books again, from the posted rows, apart from the
 * database's own triggers. Every journal balances and adds up to its total, with two lines or more; the debits and
 * credits of the books are equal; every line's account takes postings and its party fits the account; the journals of
 * each financial year are exactly the numbers handed out for it; no journal went into a month closed when it was
 * posted; every reversal mirrors its journal; and every module's subledger ties to its control account (each
 * SubledgerChecks tagged `ledger.subledger_checks`, plan N9). With $period, only that month's journals (and its
 * year's numbering); the subledger checks always run whole. Read-only.
 */
final readonly class LedgerVerifier
{
    public function __construct(private Container $container) {}

    public function run(?FiscalPeriod $period = null): VerifyResult
    {
        $periodId = $period?->id;
        $findings = [];

        foreach (VerifyQueries::unbalancedJournals($periodId) as $row) {
            $findings[] = self::finding('ledger.verify.unbalanced', [
                'journal' => $row['journal'],
                'lines' => $row['lines'],
                'debit' => self::money($row['debit']),
                'credit' => self::money($row['credit']),
                'total' => self::money($row['total']),
            ]);
        }

        $totals = VerifyQueries::totals($periodId);
        if ($totals['debit'] !== $totals['credit']) {
            $findings[] = self::finding('ledger.verify.totals', ['debit' => self::money($totals['debit']), 'credit' => self::money($totals['credit'])]);
        }

        foreach (VerifyQueries::misfitLines($periodId) as $row) {
            $findings[] = self::finding('ledger.verify.misfit_line', $row);
        }

        foreach (VerifyQueries::numberingGaps($periodId) as $row) {
            $findings[] = self::finding('ledger.verify.numbering_gap', $row);
        }

        foreach (VerifyQueries::postedWhileClosed($periodId) as $row) {
            $findings[] = self::finding('ledger.verify.posted_while_closed', $row);
        }

        foreach (VerifyQueries::badReversals($periodId) as $row) {
            $findings[] = self::finding('ledger.verify.bad_reversal', $row);
        }

        /** @var iterable<SubledgerChecks> $subledgers */
        $subledgers = $this->container->tagged(SubledgerChecks::TAG);
        foreach ($subledgers as $subledger) {
            foreach ($subledger->checks() as $check) {
                array_push($findings, ...$check->run());
            }
        }

        return new VerifyResult($findings);
    }

    /** @param  array<string, int|string>  $replace */
    private static function finding(string $check, array $replace): Finding
    {
        return new Finding($check, __($check, $replace));
    }

    private static function money(int $chhetrum): string
    {
        return Money::chhetrum($chhetrum)->format();
    }
}
