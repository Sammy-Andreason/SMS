<?php

declare(strict_types=1);

namespace App\Modules\Banking\Queries;

use App\Modules\Banking\MatchStatus;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Ledger\Contracts\MoneyLine;
use App\Modules\Ledger\Contracts\MoneyLines;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * What is matched and cleared on a bank (design 3.10; plan F3a, M3), read in the current school.
 *
 * Two different sums: what a statement line or a journal line has TAKEN is every unvoided match on it, proposals and
 * stale matches included, as the two database triggers count them (MatchTriggers::within, MoneyLineGuard); what CLEARS
 * a journal line is only its confirmed unvoided matches, and nothing on a cancelled journal line (a document voided:
 * M3). A match is stale when it stands on a cancelled journal line: it no longer clears it, yet still takes its
 * statement line, which stays out of matching until the accountant voids that match.
 */
final readonly class MatchReads
{
    public function __construct(private MoneyLines $moneyLines) {}

    /**
     * What every unvoided match (stale ones and proposals included) takes of each of $statementLineIds, by line id;
     * a line with none is left out.
     *
     * @param  list<string>  $statementLineIds
     * @return array<string, Money>
     */
    public function matchedAmount(array $statementLineIds): array
    {
        return self::sums('bank_statement_line_id', $statementLineIds, confirmedOnly: false);
    }

    /**
     * What each of $journalLineIds has taken in unvoided matches of any status, by journal line id; one with none is
     * left out. What the matcher can still offer of a journal line is its amount less this.
     *
     * @param  list<string>  $journalLineIds
     * @return array<string, Money>
     */
    public function takenAmount(array $journalLineIds): array
    {
        return self::sums('journal_line_id', $journalLineIds, confirmedOnly: false);
    }

    /**
     * What confirmed, unvoided matches clear of each of $journalLineIds, by journal line id, none for a line now
     * cancelled (M3); a line with none is left out.
     *
     * @param  list<string>  $journalLineIds
     * @return array<string, Money>
     */
    public function clearedAmount(array $journalLineIds): array
    {
        $standing = $this->moneyLines->byIds($journalLineIds);

        return array_filter(
            self::sums('journal_line_id', $journalLineIds, confirmedOnly: true),
            fn (string $id): bool => isset($standing[$id]) && ! $standing[$id]->cancelled,
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * The bank's statement lines not yet wholly taken by unvoided matches (a proposal or a stale match takes its share;
     * the screens show those apart), earliest first, each with what is left of it.
     *
     * @return list<array{line: BankStatementLine, remaining: Money}>
     */
    public function unmatchedLines(BankAccount $bank): array
    {
        $lines = BankStatementLine::query()->where('bank_account_id', $bank->id)->orderBy('txn_date')->orderBy('id')->get();
        $taken = $this->matchedAmount(array_values($lines->modelKeys()));
        $open = [];
        foreach ($lines as $line) {
            $remaining = $line->money_in_amount->plus($line->money_out_amount)->minusAllowingNegative($taken[$line->id] ?? Money::zero());
            if ($remaining->isPositive()) {
                $open[] = ['line' => $line, 'remaining' => $remaining];
            }
        }

        return $open;
    }

    /**
     * The journal lines on the bank's ledger account dated up to $asOf that are not wholly cleared, in posting order,
     * each with what is not cleared. A cancelled line (its document voided) and a line of the opening journal (no
     * statement shows it, L4 carry) count as cleared and are never listed.
     *
     * @return list<array{line: MoneyLine, uncleared: Money}>
     */
    public function unclearedLines(BankAccount $bank, CarbonImmutable $asOf): array
    {
        $lines = array_values(array_filter($this->moneyLines->on($bank->ledger_account_id, null, $asOf), fn (MoneyLine $line): bool => ! $line->cancelled && ! $line->opening));
        $cleared = $this->clearedAmount(array_map(fn (MoneyLine $line): string => $line->id, $lines));
        $open = [];
        foreach ($lines as $line) {
            $uncleared = $line->amount->minusAllowingNegative($cleared[$line->id] ?? Money::zero());
            if ($uncleared->isPositive()) {
                $open[] = ['line' => $line, 'uncleared' => $uncleared];
            }
        }

        return $open;
    }

    /**
     * The bank's unvoided matches, confirmed or proposed, on a journal line now cancelled (its document voided after
     * the match: M3), oldest first.
     *
     * @return list<BankMatch>
     */
    public function staleMatches(BankAccount $bank): array
    {
        $matches = array_values(BankMatch::query()->where('bank_account_id', $bank->id)->whereNull('voided_at')->orderBy('created_at')->orderBy('id')->get()->all());
        $cancelled = $this->cancelled($matches);

        return array_values(array_filter($matches, fn (BankMatch $match): bool => isset($cancelled[$match->journal_line_id])));
    }

    /**
     * Of $statementLineIds, those with a stale match, as a set.
     *
     * @param  list<string>  $statementLineIds
     * @return array<string, true>
     */
    public function staleLines(array $statementLineIds): array
    {
        if ($statementLineIds === []) {
            return [];
        }
        $matches = array_values(BankMatch::query()->whereIn('bank_statement_line_id', $statementLineIds)->whereNull('voided_at')->get(['id', 'bank_statement_line_id', 'journal_line_id'])->all());
        $cancelled = $this->cancelled($matches);
        $stale = [];
        foreach ($matches as $match) {
            if (isset($cancelled[$match->journal_line_id])) {
                $stale[$match->bank_statement_line_id] = true;
            }
        }

        return $stale;
    }

    /**
     * Of the journal lines $matches stand on, those now cancelled (or no longer read as a money line), as a set.
     *
     * @param  list<BankMatch>  $matches
     * @return array<string, true>
     */
    private function cancelled(array $matches): array
    {
        $ids = array_values(array_unique(array_map(fn (BankMatch $match): string => $match->journal_line_id, $matches)));
        $lines = $this->moneyLines->byIds($ids);
        $cancelled = [];
        foreach ($ids as $id) {
            if (! isset($lines[$id]) || $lines[$id]->cancelled) {
                $cancelled[$id] = true;
            }
        }

        return $cancelled;
    }

    /**
     * The pairs [statement line id, journal line id] of $statementLineIds the accountant voided a match of: the
     * matcher never makes them again (D45; a match by hand still can).
     *
     * @param  list<string>  $statementLineIds
     * @return list<array{string, string}>
     */
    public function declinedPairs(array $statementLineIds): array
    {
        if ($statementLineIds === []) {
            return [];
        }

        return array_values(BankMatch::query()->whereIn('bank_statement_line_id', $statementLineIds)->whereNotNull('voided_at')->get(['bank_statement_line_id', 'journal_line_id'])
            ->map(fn (BankMatch $match): array => [$match->bank_statement_line_id, $match->journal_line_id])->all());
    }

    /** Whether a match of $statementLineId and $journalLineId stands. */
    public function standing(string $statementLineId, string $journalLineId): bool
    {
        return BankMatch::query()->where('bank_statement_line_id', $statementLineId)->where('journal_line_id', $journalLineId)->whereNull('voided_at')->exists();
    }

    /**
     * Unvoided matches summed by $column over $ids, confirmed ones only when asked; a sum of nothing is left out.
     *
     * @param  'bank_statement_line_id'|'journal_line_id'  $column
     * @param  list<string>  $ids
     * @return array<string, Money>
     */
    private static function sums(string $column, array $ids, bool $confirmedOnly): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = DB::table('bank_matches')->whereIn($column, array_values(array_unique($ids)))->whereNull('voided_at')
            ->when($confirmedOnly, fn ($query) => $query->where('status', MatchStatus::Confirmed->value))
            ->groupBy($column)->select($column.' as id')->selectRaw('sum(amount)::bigint as total')->get();
        $sums = [];
        foreach ($rows as $row) {
            $fields = get_object_vars($row);
            $id = $fields['id'] ?? null;
            $total = $fields['total'] ?? null;
            if (! is_string($id) || ! is_int($total)) {
                throw new LogicException('A match total came back without its id or sum.');
            }
            $sums[$id] = Money::chhetrum($total);
        }

        return $sums;
    }
}
