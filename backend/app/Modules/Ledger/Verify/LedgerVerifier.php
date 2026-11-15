<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Verify;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\Finding;
use App\Modules\Ledger\Contracts\SubledgerChecks;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Queries\VerifyQueries;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;

/**
 * ledger:verify (design 5.1, 10.2): checks the current school's books again, from the posted rows, apart from the
 * database's own triggers. Every journal balances and adds up to its total, with two lines or more; the debits and
 * credits of the books are equal; every line's account takes postings and its party fits the account; only an opening journal, or its reversal, posts
 * accumulated surplus; the journals of
 * each financial year are exactly the numbers handed out for it; no journal went into a month closed when it was
 * posted; none is dated before the switch-over date (or posted with none); every reversal mirrors its journal; and every module's subledger ties to its control account (each
 * SubledgerChecks tagged `ledger.subledger_checks`, plan N9). With $period, only that month's journals (and its
 * year's numbering); the subledger checks always run whole. Read-only.
 */
final readonly class LedgerVerifier
{
    /** The columns of a finding's row that are amounts in chhetrum. */
    private const array AMOUNTS = ['debit', 'credit', 'total'];

    public function __construct(private Container $container, private BooksSetup $books) {}

    public function run(?FiscalPeriod $period = null): VerifyResult
    {
        $periodId = $period?->id;
        $findings = [];

        foreach (VerifyQueries::unbalancedJournals($periodId) as $row) {
            $findings[] = self::finding('ledger.verify.unbalanced', $row);
        }

        $totals = VerifyQueries::totals($periodId);
        if ($totals['debit'] !== $totals['credit']) {
            $findings[] = self::finding('ledger.verify.totals', $totals);
        }

        foreach (['misfit_line' => VerifyQueries::misfitLines($periodId), 'surplus_outside_opening' => VerifyQueries::surplusOutsideOpening($periodId), 'numbering_gap' => VerifyQueries::numberingGaps($periodId), 'posted_while_closed' => VerifyQueries::postedWhileClosed($periodId), 'bad_reversal' => VerifyQueries::badReversals($periodId)] as $check => $rows) {
            foreach ($rows as $row) {
                $findings[] = self::finding("ledger.verify.{$check}", $row);
            }
        }

        $switchOver = $this->books->switchOverDate();
        foreach (VerifyQueries::beforeSwitchOver($periodId, $switchOver?->toDateString()) as $row) {
            $findings[] = self::finding('ledger.verify.before_switch_over', [
                ...$row,
                'date' => CarbonImmutable::parse((string) $row['date'])->translatedFormat('j F Y'),
                'switch_over' => $switchOver?->translatedFormat('j F Y') ?? (string) __('ledger.verify.no_switch_over'),
            ]);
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

    /**
     * The finding of $check, its message filled from $row; the amounts (debit, credit, total) shown as money.
     *
     * @param  array<string, int|string>  $row
     */
    private static function finding(string $check, array $row): Finding
    {
        foreach (self::AMOUNTS as $column) {
            if (is_int($row[$column] ?? null)) {
                $row[$column] = Money::chhetrum($row[$column])->format();
            }
        }

        return new Finding($check, __($check, $row));
    }
}
