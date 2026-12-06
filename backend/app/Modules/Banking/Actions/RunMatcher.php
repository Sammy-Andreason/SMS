<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\Calculation\Candidate;
use App\Modules\Banking\Calculation\Matcher;
use App\Modules\Banking\Calculation\StatementLineView;
use App\Modules\Banking\MatchStatus;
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
use App\Platform\Database\Transactions;
use App\Platform\Money\Money;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Contracts\Container\Container;
use LogicException;

/**
 * Runs the matcher on a bank (design 3.10, D45; plan F3a): proposes and confirms matches for its statement lines still
 * unmatched (Calculation\Matcher). A system Action: it checks no permission, as it runs after an import (whoever
 * imported, MatchBankLinesJob) and nightly with nobody signed in; the Reconcile screen's "Match now" checks
 * banking.reconcile itself before calling it (F3b).
 *
 * handle() runs one bank in one transaction, all() every live bank of the school, each in its own transaction. Under
 * the bank's details row FOR UPDATE (EnsureBankAccounts::lockOne(), lock order step 5, as an import and every match
 * take it, so two runs, or a run and a match by hand, never pair one line twice): the lines not wholly taken by
 * unvoided matches, leaving out a line with a stale match (M3: matched to a journal line now cancelled, until the
 * accountant voids that match); the candidates, the bank's journal lines with what unvoided matches have not taken
 * and their documents' reference keys (SourceReferences, each module its own); the pairs the accountant voided, never
 * made again; the date window (setting `banking.match.date_window_days`). It drops nothing and changes no match, so
 * running it twice adds nothing twice.
 *
 * A run that made anything writes one `banking.match.confirmed` audit event (automatic: true) with what it confirmed
 * and proposed: per handle() call, and one for the whole of all(); a run that made nothing writes none.
 */
final readonly class RunMatcher
{
    public const string AUDIT = 'banking.match.confirmed';

    public function __construct(
        private CurrentSchool $current,
        private EnsureBankAccounts $details,
        private MoneyAccounts $accounts,
        private MoneyLines $moneyLines,
        private MatchReads $reads,
        private Settings $settings,
        private SchoolClock $clock,
        private AuditWriter $audit,
        private Container $container,
    ) {}

    /** @return array{confirmed: int, proposed: int} */
    public function handle(BankAccount $account): array
    {
        $this->current->require();

        return Transactions::run(function () use ($account): array {
            $counts = $this->match($account);
            $this->audited($counts, ['bank_account_id' => $account->id]);

            return $counts;
        });
    }

    /**
     * handle() for every live bank of the school, each in a transaction of its own; one audit event for the run.
     *
     * @return array{confirmed: int, proposed: int}
     */
    public function all(): array
    {
        $this->current->require();
        $total = ['confirmed' => 0, 'proposed' => 0];
        $banks = 0;
        foreach ($this->accounts->list(MoneyKind::Bank) as $bank) {
            $counts = Transactions::run(fn (): array => $this->match($this->details->lockOne($bank->id)));
            $total = ['confirmed' => $total['confirmed'] + $counts['confirmed'], 'proposed' => $total['proposed'] + $counts['proposed']];
            $banks++;
        }
        $this->audited($total, ['bank_accounts' => $banks]);

        return $total;
    }

    /**
     * The run on $account's bank, in the caller's transaction.
     *
     * @return array{confirmed: int, proposed: int}
     */
    private function match(BankAccount $account): array
    {
        $bank = $this->details->lockOne($account->ledger_account_id);
        if ($bank->id !== $account->id) {
            throw new LogicException('The bank details row is not the one the matcher was asked for.');
        }

        $open = $this->reads->unmatchedLines($bank);
        $stale = $this->reads->staleLines(array_map(fn (array $row): string => $row['line']->id, $open));
        $lines = [];
        foreach ($open as ['line' => $line, 'remaining' => $remaining]) {
            if (! isset($stale[$line->id])) {
                $lines[] = new StatementLineView($line->id, $line->txn_date, $line->money_in_amount->isPositive() ? 'in' : 'out', $remaining, $line->reference_key);
            }
        }
        if ($lines === []) {
            return ['confirmed' => 0, 'proposed' => 0];
        }

        $proposals = Matcher::propose(
            $lines,
            $this->candidates($bank),
            $this->settings->int('banking.match.date_window_days'),
            $this->reads->declinedPairs(array_map(fn (StatementLineView $line): string => $line->id, $lines)),
        );

        $directions = [];
        foreach ($lines as $line) {
            $directions[$line->id] = $line->direction;
        }
        $counts = ['confirmed' => 0, 'proposed' => 0];
        foreach ($proposals as $proposal) {
            $confirmed = $proposal->status === MatchStatus::Confirmed;
            (new BankMatch([
                'bank_statement_line_id' => $proposal->statementLineId,
                'bank_account_id' => $bank->id,
                'ledger_account_id' => $bank->ledger_account_id,
                'side' => ($directions[$proposal->statementLineId] === 'in' ? Side::Debit : Side::Credit)->value,
                'journal_line_id' => $proposal->journalLineId,
                'amount' => $proposal->amount,
                'method' => $proposal->method,
                'status' => $proposal->status,
                'confirmed_at' => $confirmed ? now() : null,
            ]))->save();
            $counts[$confirmed ? 'confirmed' : 'proposed']++;
        }

        return $counts;
    }

    /**
     * The bank's journal lines up to today with what unvoided matches have not taken of them, and their documents'
     * reference keys. Cancelled and opening lines go too: the matcher leaves them out itself.
     *
     * @return list<Candidate>
     */
    private function candidates(BankAccount $bank): array
    {
        $lines = $this->moneyLines->on($bank->ledger_account_id, null, $this->clock->today());
        $taken = $this->reads->takenAmount(array_map(fn (MoneyLine $line): string => $line->id, $lines));

        $bySource = [];
        foreach ($lines as $line) {
            $bySource[$line->sourceType][] = $line->sourceId;
        }
        $keys = [];
        foreach ($bySource as $sourceType => $sourceIds) {
            foreach ($this->container->tagged(SourceReferences::TAG) as $references) {
                if ($references instanceof SourceReferences) {
                    foreach ($references->referenceKeys($sourceType, array_values(array_unique($sourceIds))) as $sourceId => $key) {
                        $keys[$sourceType.' '.$sourceId] = $key;
                    }
                }
            }
        }

        return array_map(fn (MoneyLine $line): Candidate => new Candidate(
            $line,
            $line->amount->minusAllowingNegative($taken[$line->id] ?? Money::zero()),
            $keys[$line->sourceType.' '.$line->sourceId] ?? null,
        ), $lines);
    }

    /**
     * One audit event for a run that made anything.
     *
     * @param  array{confirmed: int, proposed: int}  $counts
     * @param  array<string, string|int>  $about
     */
    private function audited(array $counts, array $about): void
    {
        if ($counts['confirmed'] + $counts['proposed'] > 0) {
            $this->audit->record(self::AUDIT, after: ['automatic' => true, ...$counts, ...$about]);
        }
    }
}
