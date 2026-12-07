<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Calculation\Candidate;
use App\Modules\Banking\Calculation\Matcher;
use App\Modules\Banking\Calculation\StatementLineView;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Queries\MatchReads;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Contracts\MoneyLine;
use App\Modules\Ledger\Contracts\MoneyLines;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Contracts\SourceReferences;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Money\Money;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Runs the matcher on a bank (design 3.10, D45; plan F3a): proposes and confirms matches for its statement lines still
 * open (Calculation\Matcher). handle() is a person's run of one bank (the Reconcile screen's "Match now") and needs
 * banking.reconcile (phase F cleanup 14: the guard rail is the Action's, not only the screen's); run() and all() are the
 * system's (MatchBankLinesJob, after an import as whoever imported and nightly with nobody signed in) and check none.
 *
 * handle() and run() run one bank, all() every live bank of the school; each bank in a transaction of its own, under its details
 * row FOR UPDATE (EnsureBankAccounts::lockOne(), lock order step 5, taken once; an import and every match take it too,
 * so two runs, or a run and a match by hand, never pair one line twice). A run reads only what is open: the statement
 * lines not wholly taken (worked out in the database), less a line with a stale match (M3, until the accountant voids
 * that match); the bank's journal lines dated from the reference window before the earliest open line to the reference
 * window after the latest (setting `banking.match.reference_window_days`, 90 days: a cheque clears weeks after its
 * receipt, plan F3b; that bounds the read, and the Matcher holds each reference match to a line and an entry at most
 * that many days apart), with what unvoided matches have not taken of them, and the reference keys of the documents
 * behind those with something left (SourceReferences, one call per module); of those, a line with no key is offered
 * only within the date window of the open lines (setting `banking.match.date_window_days`), the only rule it can meet
 * (by amount; the Matcher holds each proposal to the window of its own line). Every pair
 * matched on the open lines before, standing (even in part) or voided (turned down), is never proposed. It drops
 * nothing and changes no match, so running it twice adds nothing twice; a proposal that meets a match of its pair made
 * meanwhile (the unique index) is skipped in a savepoint of its own, not the run.
 *
 * Each bank's run that made anything writes one `banking.match.run` audit event, in its own transaction, with what it
 * confirmed and proposed and the bank; a run that made nothing writes none. In all() a bank that fails is left and the
 * others still run and are audited; all() then fails with the first failure (the queue reports it), the later ones
 * reported as they happen, so each failure is reported once.
 */
final readonly class RunMatcher
{
    public const string AUDIT = 'banking.match.run';

    public function __construct(
        private CurrentSchool $current,
        private EnsureBankAccounts $details,
        private MoneyAccounts $accounts,
        private MoneyLines $moneyLines,
        private MatchReads $reads,
        private Settings $settings,
        private AuditWriter $audit,
        private Container $container,
    ) {}

    /**
     * A person's run of $account: banking.reconcile, then run().
     *
     * @return array{confirmed: int, proposed: int}
     */
    public function handle(BankAccount $account): array
    {
        AccessContext::require(BankingPermission::RECONCILE);

        return $this->run($account);
    }

    /**
     * The system's run of $account: no permission checked (MatchBankLinesJob).
     *
     * @return array{confirmed: int, proposed: int}
     */
    public function run(BankAccount $account): array
    {
        $this->current->require();

        return $this->runOn($account->ledger_account_id);
    }

    /**
     * run() for every live bank of the school, in code order; a bank that fails is left and the rest run, then a
     * RuntimeException naming how many failed, the first as its previous (each later one reported).
     *
     * @return array{confirmed: int, proposed: int}
     */
    public function all(): array
    {
        $this->current->require();
        $total = ['confirmed' => 0, 'proposed' => 0];
        $failed = null;
        $failures = 0;
        foreach ($this->accounts->list(MoneyKind::Bank) as $bank) {
            try {
                $counts = $this->runOn($bank->id);
                $total = ['confirmed' => $total['confirmed'] + $counts['confirmed'], 'proposed' => $total['proposed'] + $counts['proposed']];
            } catch (Throwable $e) {
                // The first goes out with the RuntimeException below; each later one is reported here, so none twice.
                if ($failed === null) {
                    $failed = $e;
                } else {
                    report($e);
                }
                $failures++;
            }
        }
        if ($failed !== null) {
            throw new RuntimeException("The matcher failed on {$failures} bank account(s); the others were matched.", previous: $failed);
        }

        return $total;
    }

    /**
     * One bank's run, in its own transaction, audited there.
     *
     * @return array{confirmed: int, proposed: int}
     */
    private function runOn(string $ledgerAccountId): array
    {
        return Transactions::run(function () use ($ledgerAccountId): array {
            $bank = $this->details->lockOne($ledgerAccountId);
            $counts = $this->match($bank);
            if ($counts['confirmed'] + $counts['proposed'] > 0) {
                $this->audit->record(self::AUDIT, $bank, after: [...$counts, 'bank_account_id' => $bank->id]);
            }

            return $counts;
        });
    }

    /**
     * The run on $bank (its details row, locked by the caller).
     *
     * @return array{confirmed: int, proposed: int}
     */
    private function match(BankAccount $bank): array
    {
        $open = $this->reads->unmatchedLines($bank);
        $onLines = $this->reads->onLines(array_map(fn (array $row): string => $row['line']->id, $open));
        $lines = [];
        $sides = [];
        foreach ($open as ['line' => $line, 'remaining' => $remaining]) {
            if (! isset($onLines['stale'][$line->id])) {
                $lines[] = new StatementLineView($line->id, $line->txn_date, Side::from($line->side()), $remaining, $line->reference_key);
                $sides[$line->id] = $line->side();
            }
        }
        if ($lines === []) {
            return ['confirmed' => 0, 'proposed' => 0];
        }

        $window = $this->settings->int('banking.match.date_window_days');
        $reference = $this->settings->int('banking.match.reference_window_days');
        $keyed = max($window, $reference);
        // The open lines come earliest first: candidates with a key within the reference window of the first and of the
        // last, those without one within the date window.
        $first = $lines[0]->date;
        $last = $lines[count($lines) - 1]->date;
        $candidates = array_values(array_filter(
            $this->candidates($bank, $first->subDays($keyed), $last->addDays($keyed)),
            fn (Candidate $candidate): bool => $candidate->referenceKey !== null
                || ($candidate->line->entryDate->greaterThanOrEqualTo($first->subDays($window)) && $candidate->line->entryDate->lessThanOrEqualTo($last->addDays($window))),
        ));

        $counts = ['confirmed' => 0, 'proposed' => 0];
        foreach (Matcher::propose($lines, $candidates, $window, $reference, $onLines['pairs']) as $proposal) {
            $match = BankMatch::pairing($bank, $proposal->statementLineId, $sides[$proposal->statementLineId], $proposal->journalLineId, $proposal->amount, $proposal->method, $proposal->status, null);
            try {
                DB::transaction(fn () => $match->save());
            } catch (UniqueConstraintViolationException) {
                continue;
            }
            $counts[$proposal->status->value]++;
        }

        return $counts;
    }

    /**
     * The bank's journal lines dated $from to $to with what unvoided matches have not taken of them, and the reference
     * keys of the documents behind those still open. Cancelled and opening lines come too: the matcher leaves them out.
     *
     * @return list<Candidate>
     */
    private function candidates(BankAccount $bank, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $lines = $this->moneyLines->on($bank->ledger_account_id, $from, $to);
        $taken = $this->reads->takenAmount(array_map(fn (MoneyLine $line): string => $line->id, $lines));
        $remaining = [];
        $idsByType = [];
        foreach ($lines as $line) {
            $remaining[$line->id] = $line->amount->minusAllowingNegative($taken[$line->id] ?? Money::zero());
            if ($remaining[$line->id]->isPositive() && ! $line->cancelled && ! $line->opening) {
                $idsByType[$line->sourceType][] = $line->sourceId;
            }
        }

        $keys = [];
        foreach ($idsByType === [] ? [] : $this->container->tagged(SourceReferences::TAG) as $references) {
            if ($references instanceof SourceReferences) {
                foreach ($references->referenceKeys($idsByType) as $sourceType => $bySource) {
                    foreach ($bySource as $sourceId => $key) {
                        $keys[$sourceType.' '.$sourceId] = $key;
                    }
                }
            }
        }

        return array_map(fn (MoneyLine $line): Candidate => new Candidate($line, $remaining[$line->id], $keys[$line->sourceType.' '.$line->sourceId] ?? null), $lines);
    }
}
