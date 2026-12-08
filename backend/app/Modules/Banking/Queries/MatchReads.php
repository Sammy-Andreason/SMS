<?php

declare(strict_types=1);

namespace App\Modules\Banking\Queries;

use App\Modules\Banking\MatchStatus;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Models\BankReconciliation;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\MoneyLine;
use App\Modules\Ledger\Contracts\MoneyLines;
use App\Platform\Database\IdChunks;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * What is matched and cleared on a bank (design 3.10; plan F3a, M3), read in the current school.
 *
 * Two different sums: what a statement line or a journal line has TAKEN is every unvoided match on it, proposals and
 * stale matches included, as the two database triggers count them (MatchTriggers::within, MoneyLineGuard); what CLEARS
 * a journal line is only its confirmed unvoided matches, and nothing on a cancelled journal line (a document voided:
 * M3) unless the line and its partner (the mirror on the other side of the reversal) are both wholly matched by
 * confirmed matches: a bounced cheque, its deposit matched to the voided receipt and its bounce to the reversal (plan
 * F3b), which then clear each other as of the reversal's day (MoneyLine::$cancelledOn, F4's to use). A match is stale
 * when it stands, confirmed or proposed, on a cancelled journal line whose pair is not so matched: it does not clear
 * it, yet still takes its statement line, which stays out of matching until the accountant matches the partner or
 * voids that match.
 *
 * Reads that grow with a bank's history work in SQL (what is left of each statement line), in chunks of ids
 * (IdChunks), so none can pass PostgreSQL's limit on bound parameters (fix round 1), or a window of the books or a
 * chunk of matches at a time (moneyLinesUpTo(), staleMatches(); plan F4, the F3a review's carry), so none holds a
 * bank's whole history at once.
 *
 * A completed reconciliation (F4) is in doubt once a match it counted is voided or stale, or a statement line up to its
 * day came in since (inDoubt()).
 */
final readonly class MatchReads
{
    /** How many months of the books one read of moneyLinesUpTo() takes. */
    private const int WINDOW_MONTHS = 3;

    /** How many matches staleMatches() reads at a time. */
    private const int MATCH_CHUNK = 1000;

    public function __construct(private MoneyLines $moneyLines, private BooksSetup $books, private LinesInBooks $inBooks) {}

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
     * cancelled (M3) unless it and its partner are both wholly matched (F3b); a line with none is left out.
     *
     * @param  list<string>  $journalLineIds
     * @return array<string, Money>
     */
    public function clearedAmount(array $journalLineIds): array
    {
        $standing = $this->moneyLines->byIds($journalLineIds);
        $pairs = $this->pairsMatched($standing);

        return array_filter(
            self::sums('journal_line_id', $journalLineIds, confirmedOnly: true),
            fn (string $id): bool => isset($standing[$id]) && (! $standing[$id]->cancelled || isset($pairs[$id])),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * The bank's statement lines not yet wholly taken by unvoided matches (a proposal or a stale match takes its share;
     * the screens show those apart), earliest first, each with what is left of it. What is left is worked out in the
     * database, so a line wholly matched is never read.
     *
     * @return list<array{line: BankStatementLine, remaining: Money}>
     */
    public function unmatchedLines(BankAccount $bank): array
    {
        $lines = $this->openLines($bank)
            ->orderBy('bank_statement_lines.txn_date')->orderBy('bank_statement_lines.id')
            ->get();

        $open = [];
        foreach ($lines as $line) {
            $open[] = ['line' => $line, 'remaining' => $line->amount()->minus(self::takenOf($line))];
        }

        return $open;
    }

    /**
     * What the Reconcile list of banks shows of $bank (plan F3b): how many of its statement lines are not yet wholly
     * taken (as unmatchedLines(), counted in the database), how many proposals wait to be confirmed, and how many
     * matches are stale (on an entry voided since).
     *
     * @return array{unmatched: int, proposed: int, stale: int}
     */
    public function counts(BankAccount $bank): array
    {
        return [
            'unmatched' => $this->unmatchedCount($bank),
            'proposed' => BankMatch::query()->where('bank_account_id', $bank->id)->whereNull('voided_at')->where('status', MatchStatus::Proposed->value)->count(),
            'stale' => count($this->staleMatches($bank)),
        ];
    }

    /**
     * Whether a statement line of $bank in the books dated up to $day has something no unvoided match takes (a
     * proposal takes its share), or, when $confirmedOnly, something no confirmed unvoided match takes.
     */
    public function anyOpenUpTo(BankAccount $bank, CarbonImmutable $day, bool $confirmedOnly = false): bool
    {
        return $this->openLines($bank, $confirmedOnly)->where('bank_statement_lines.txn_date', '<=', $day->toDateString())->exists();
    }

    /** How many of the bank's statement lines are not yet wholly taken (as unmatchedLines()), counted in the database. */
    public function unmatchedCount(BankAccount $bank): int
    {
        return $this->openLines($bank)->count();
    }

    /**
     * The bank's statement lines in the books (LinesInBooks) not wholly taken by unvoided matches (confirmed ones only
     * when asked), each with `taken_chhetrum`, in no order.
     *
     * @return Builder<BankStatementLine>
     */
    private function openLines(BankAccount $bank, bool $confirmedOnly = false): Builder
    {
        $lines = self::withTaken($bank, $confirmedOnly)->whereRaw(self::NOT_WHOLLY_TAKEN);
        $this->inBooks->scope($lines);

        return $lines;
    }

    /** Of a line read through withTaken(): it is not wholly taken. */
    public const string NOT_WHOLLY_TAKEN = 'bank_statement_lines.money_in_amount + bank_statement_lines.money_out_amount > coalesce(m.taken, 0)';

    /**
     * $bank's statement lines, each with what its unvoided matches (confirmed ones only when asked) take of it, as `m`
     * (NOT_WHOLLY_TAKEN reads it); select `bank_statement_lines.*` and `taken_chhetrum` (takenOf()) to read them. The one
     * spelling of "what is taken of a line" (phase F cleanup 12).
     *
     * @return Builder<BankStatementLine>
     */
    public static function withTaken(BankAccount $bank, bool $confirmedOnly): Builder
    {
        $taken = DB::table('bank_matches')->where('bank_account_id', $bank->id)->whereNull('voided_at')
            ->when($confirmedOnly, fn (QueryBuilder $query) => $query->where('status', MatchStatus::Confirmed->value))
            ->groupBy('bank_statement_line_id')->select('bank_statement_line_id')->selectRaw('sum(amount)::bigint as taken');

        return BankStatementLine::query()
            ->leftJoinSub($taken, 'm', fn (JoinClause $join) => $join->on('m.bank_statement_line_id', '=', 'bank_statement_lines.id'))
            ->where('bank_statement_lines.bank_account_id', $bank->id)
            ->select('bank_statement_lines.*')->selectRaw('coalesce(m.taken, 0)::bigint as taken_chhetrum');
    }

    /** What is taken of $line, read through withTaken(). */
    public static function takenOf(BankStatementLine $line): Money
    {
        $taken = $line->getAttribute('taken_chhetrum');

        return Money::chhetrum(is_int($taken) ? $taken : throw new LogicException('A line came back without what was taken of it.'));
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
        $open = [];
        foreach ($this->moneyLinesUpTo($bank, $asOf) as $window) {
            $open = [...$open, ...$this->unclearedOf($window)];
        }

        return $open;
    }

    /**
     * Of $window (a window of moneyLinesUpTo()), the lines not wholly cleared now, as unclearedLines() lists them: a
     * walk of the books that reads something else as well asks this of each window (ReconciliationReads).
     *
     * @param  list<MoneyLine>  $window
     * @return list<array{line: MoneyLine, uncleared: Money}>
     */
    public function unclearedOf(array $window): array
    {
        $lines = array_values(array_filter($window, fn (MoneyLine $line): bool => ! $line->cancelled && ! $line->opening));
        // None of these is cancelled, so what confirmed matches take of them is what clears them.
        $cleared = self::sums('journal_line_id', array_map(fn (MoneyLine $line): string => $line->id, $lines), confirmedOnly: true);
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
     * The money lines on $bank's ledger account dated up to $asOf, in posting order, a window of the books at a time
     * (WINDOW_MONTHS from the switch-over day; the first window takes anything before it too), so a read of the books'
     * whole history never holds it all at once.
     *
     * @return iterable<list<MoneyLine>>
     */
    public function moneyLinesUpTo(BankAccount $bank, CarbonImmutable $asOf): iterable
    {
        $start = $this->books->switchOverDate();
        if ($start === null || $start->greaterThan($asOf)) {
            yield $this->moneyLines->on($bank->ledger_account_id, null, $asOf);

            return;
        }
        $from = null;
        $to = $start->addMonthsNoOverflow(self::WINDOW_MONTHS)->subDay();
        while (true) {
            yield $this->moneyLines->on($bank->ledger_account_id, $from, $to->lessThan($asOf) ? $to : $asOf);
            if (! $to->lessThan($asOf)) {
                return;
            }
            $from = $to->addDay();
            $to = $from->addMonthsNoOverflow(self::WINDOW_MONTHS)->subDay();
        }
    }

    /**
     * The bank's unvoided matches, confirmed or proposed, on a journal line now cancelled (its document voided after
     * the match: M3), in no order; only those on statement lines dated up to $linesUpTo when given. Read a chunk of
     * matches at a time (plan F4).
     *
     * @return list<BankMatch>
     */
    public function staleMatches(BankAccount $bank, ?CarbonImmutable $linesUpTo = null): array
    {
        $stale = [];
        BankMatch::query()->where('bank_account_id', $bank->id)->whereNull('voided_at')
            ->when($linesUpTo !== null, fn (Builder $query) => $query->whereIn('bank_statement_line_id', BankStatementLine::query()
                ->select('id')->where('bank_account_id', $bank->id)->where('txn_date', '<=', $linesUpTo?->toDateString())))
            ->chunkById(self::MATCH_CHUNK, function (Collection $chunk) use (&$stale): void {
                foreach ($this->stale(array_values($chunk->all()))['stale'] as $match) {
                    $stale[] = $match;
                }
            });

        return $stale;
    }

    /**
     * Of $matches (unvoided ones, already read), those that are stale, as staleMatches() reads them: what a screen that
     * has loaded a range's matches asks, without reading the bank's whole history (plan F4, the F3b carry). With the
     * matches' journal lines as read for it (still read as money lines), by id, so the screen reads them once (phase F
     * cleanup 7).
     *
     * @param  list<BankMatch>  $matches
     * @return array{stale: list<BankMatch>, lines: array<string, MoneyLine>}
     */
    public function staleAmong(array $matches): array
    {
        return $this->stale($matches);
    }

    /**
     * Whether the completed reconciliation $done is in doubt (plan F4, Review Focus 3): a match it counted, a confirmed
     * match (confirmed by the time it was completed) of a statement line dated up to its day against an entry dated up
     * to its day, has been voided since or is now stale (its entry voided), or its entry was voided and the pair settled
     * only since (pairedSince(): a bounced cheque's bounce matched after completing); or a statement line in the books
     * dated up to its day is not wholly matched by confirmed matches now (review minor 1: completing refused any, so one
     * imported since, or whose set-aside was voided since, has changed the statement under it); or such a line came in on
     * a statement imported since, matched or not (anyImportedSince(), re-review I-A). Its bank's stale matches up to its day
     * ($stale, as staleMatches() reads them) are read here unless given. A void at the very moment of completing counts
     * as since: a void is never missed.
     *
     * @param  list<BankMatch>|null  $stale
     */
    public function inDoubt(BankReconciliation $done, ?array $stale = null): bool
    {
        $asOf = $done->as_of;
        $bank = $done->bankAccount()->firstOrFail();
        if ($this->anyOpenUpTo($bank, $asOf, confirmedOnly: true) || $this->anyImportedSince($done)) {
            return true;
        }
        $voided = self::strings(DB::table('bank_matches as m')
            ->join('bank_statement_lines as s', 's.id', '=', 'm.bank_statement_line_id')
            ->where('m.bank_account_id', $done->bank_account_id)
            ->where('m.status', MatchStatus::Confirmed->value)
            ->where('m.confirmed_at', '<=', $done->completed_at)
            ->where('m.voided_at', '>=', $done->completed_at)
            ->where('s.txn_date', '<=', $asOf->toDateString())
            ->pluck('m.journal_line_id'));
        $stale ??= $this->staleMatches($bank, $asOf);
        $counted = array_values(array_filter($stale, fn (BankMatch $match): bool => $match->status === MatchStatus::Confirmed
            && $match->confirmed_at !== null && $match->confirmed_at->lessThanOrEqualTo($done->completed_at)));
        $entryIds = array_values(array_unique([...$voided, ...array_map(fn (BankMatch $match): string => $match->journal_line_id, $counted), ...$this->pairedSince($done)]));
        if ($entryIds === []) {
            return false;
        }
        $entries = $this->moneyLines->byIds($entryIds);

        // An entry no longer read as a money line is counted as leaned on.
        return array_any($entryIds, fn (string $id): bool => ! isset($entries[$id]) || $entries[$id]->entryDate->lessThanOrEqualTo($asOf));
    }

    /**
     * Whether a statement line of $done's bank in the books (LinesInBooks), dated up to its day, came in on a statement
     * imported after it was completed (Phase F re-review I-A, controller's ruling). Matching such a line does not settle
     * it: the statement balance $done stood on (the closing balance of a statement ending on its day) may not hold the
     * line, so only completing the day again, which reads the figures afresh, does. Imports and completing both write
     * under the bank's details row, so the database's clock at each write (`written_at`, to the microsecond) follows the
     * order they were written in, even within one second (I-A, the same second). A statement or reconciliation written
     * before that column was kept (null) is ordered by `imported_at` and `completed_at`, to the second.
     */
    private function anyImportedSince(BankReconciliation $done): bool
    {
        $lines = BankStatementLine::query()->where('bank_statement_lines.bank_account_id', $done->bank_account_id)
            ->where('bank_statement_lines.txn_date', '<=', $done->as_of->toDateString())
            ->whereIn('bank_statement_lines.bank_statement_id', BankStatement::query()->select('id')
                ->where('bank_account_id', $done->bank_account_id)->where(fn (Builder $query) => $query
                    // Both written since the database clock was kept: by it, to the microsecond.
                ->whereRaw('written_at > (select r.written_at from bank_reconciliations r where r.id = ?)', [$done->id])
                    // Either written before: by the application's times, to the second.
                ->orWhere(fn (Builder $query) => $query->where('imported_at', '>', $done->completed_at)->where(fn (Builder $query) => $query
                    ->whereNull('written_at')->orWhereRaw('(select r.written_at from bank_reconciliations r where r.id = ?) is null', [$done->id])))));
        $this->inBooks->scope($lines);

        return $lines->exists();
    }

    /**
     * The entries $done counted whose voided pair was settled only after it was completed (inDoubt()): a match confirmed
     * since then on a cancelled entry whose partner $done counted a match on. Such a pair was not wholly matched when
     * $done was completed (completing refuses a stale match), so the books as of its day have changed under it. Reads
     * only the matches confirmed since, never the bank's history. The partners' ids.
     *
     * @return list<string>
     */
    private function pairedSince(BankReconciliation $done): array
    {
        $since = self::strings(DB::table('bank_matches')->where('bank_account_id', $done->bank_account_id)->whereNull('voided_at')
            ->where('status', MatchStatus::Confirmed->value)->where('confirmed_at', '>=', $done->completed_at)
            ->pluck('journal_line_id'));
        $partners = [];
        foreach ($this->moneyLines->byIds(array_values(array_unique($since))) as $line) {
            if ($line->cancelled && $line->partnerId !== null) {
                $partners[] = $line->partnerId;
            }
        }
        if ($partners === []) {
            return [];
        }
        $leaned = [];
        foreach (IdChunks::of($partners) as $chunk) {
            $leaned = [...$leaned, ...self::strings(DB::table('bank_matches as m')
                ->join('bank_statement_lines as s', 's.id', '=', 'm.bank_statement_line_id')
                ->whereIn('m.journal_line_id', $chunk)
                ->where('m.status', MatchStatus::Confirmed->value)
                ->where('m.confirmed_at', '<=', $done->completed_at)
                ->where(fn (QueryBuilder $query) => $query->whereNull('m.voided_at')->orWhere('m.voided_at', '>=', $done->completed_at))
                ->where('s.txn_date', '<=', $done->as_of->toDateString())
                ->distinct()->pluck('m.journal_line_id'))];
        }

        return $leaned;
    }

    /**
     * $ids, journal line ids read from matches, as a list.
     *
     * @param  iterable<mixed>  $ids
     * @return list<string>
     */
    private static function strings(iterable $ids): array
    {
        $strings = [];
        foreach ($ids as $id) {
            $strings[] = is_string($id) ? $id : throw new LogicException('A match came back without its journal line.');
        }

        return $strings;
    }

    /**
     * Of $statementLineIds, those with a stale match, as a set.
     *
     * @param  list<string>  $statementLineIds
     * @return array<string, true>
     */
    public function staleLines(array $statementLineIds): array
    {
        return $this->onLines($statementLineIds)['stale'];
    }

    /**
     * What the matcher needs of the matches on $statementLineIds, in one read: every pair ever matched on them
     * ([statement line id, journal line id]: one standing, even in part, is never proposed again; one voided was turned
     * down, D45), and the lines with a stale match, as a set.
     *
     * @param  list<string>  $statementLineIds
     * @return array{pairs: list<array{string, string}>, stale: array<string, true>}
     */
    public function onLines(array $statementLineIds): array
    {
        $matches = [];
        foreach (IdChunks::of($statementLineIds) as $chunk) {
            foreach (BankMatch::query()->whereIn('bank_statement_line_id', $chunk)->get(['id', 'bank_statement_line_id', 'journal_line_id', 'voided_at']) as $match) {
                $matches[] = $match;
            }
        }
        $stale = [];
        foreach ($this->stale(array_values(array_filter($matches, fn (BankMatch $match): bool => $match->voided_at === null)))['stale'] as $match) {
            $stale[$match->bank_statement_line_id] = true;
        }

        return ['pairs' => array_map(fn (BankMatch $match): array => [$match->bank_statement_line_id, $match->journal_line_id], $matches), 'stale' => $stale];
    }

    /** Whether a match of $statementLineId and $journalLineId stands. */
    public function standing(string $statementLineId, string $journalLineId): bool
    {
        return $this->standingStatus($statementLineId, $journalLineId) !== null;
    }

    /** The status of the match of $statementLineId and $journalLineId that stands; null when none does. */
    public function standingStatus(string $statementLineId, string $journalLineId): ?MatchStatus
    {
        return BankMatch::query()->where('bank_statement_line_id', $statementLineId)->where('journal_line_id', $journalLineId)->whereNull('voided_at')->first()?->status;
    }

    /**
     * Of $matches, those on a journal line now cancelled whose pair is not wholly matched (pairsMatched()), or no
     * longer read as a money line; with the matches' journal lines as read.
     *
     * @param  list<BankMatch>  $matches
     * @return array{stale: list<BankMatch>, lines: array<string, MoneyLine>}
     */
    private function stale(array $matches): array
    {
        if ($matches === []) {
            return ['stale' => [], 'lines' => []];
        }
        $lines = $this->moneyLines->byIds(array_values(array_unique(array_map(fn (BankMatch $match): string => $match->journal_line_id, $matches))));
        $pairs = $this->pairsMatched($lines);

        return ['stale' => array_values(array_filter($matches, fn (BankMatch $match): bool => ! isset($lines[$match->journal_line_id])
            || ($lines[$match->journal_line_id]->cancelled && ! isset($pairs[$match->journal_line_id])))), 'lines' => $lines];
    }

    /**
     * Of $lines, the cancelled ones that clear with their partner (F3b, a bounced cheque): the line and its partner each
     * wholly taken by confirmed, unvoided matches (a partner is its line's mirror, of the same amount), as a set of ids.
     * Such a line is cleared by its own matches, as a line not cancelled is; any other cancelled line clears with its
     * partner (F4: as of the partner's day).
     *
     * @param  array<string, MoneyLine>  $lines
     * @return array<string, true>
     */
    public function pairsMatched(array $lines): array
    {
        $cancelled = array_filter($lines, fn (MoneyLine $line): bool => $line->cancelled && $line->partnerId !== null);
        if ($cancelled === []) {
            return [];
        }
        $ids = [];
        foreach ($cancelled as $line) {
            $ids[] = $line->id;
            $ids[] = (string) $line->partnerId;
        }
        $confirmed = self::sums('journal_line_id', $ids, confirmedOnly: true);
        $pairs = [];
        foreach ($cancelled as $line) {
            if (($confirmed[$line->id] ?? null)?->compare($line->amount) === 0 && ($confirmed[(string) $line->partnerId] ?? null)?->compare($line->amount) === 0) {
                $pairs[$line->id] = true;
            }
        }

        return $pairs;
    }

    /**
     * What confirmed, unvoided matches of statement lines dated up to $asOf take of each of $journalLineIds, by id; a
     * line with none is left out (ReconciliationReads, every figure as of the day).
     *
     * @param  list<string>  $journalLineIds
     * @return array<string, Money>
     */
    public function clearedAsOf(array $journalLineIds, CarbonImmutable $asOf): array
    {
        return self::sums('journal_line_id', $journalLineIds, confirmedOnly: true, statementLinesUpTo: $asOf);
    }

    /**
     * Unvoided matches summed by $column over $ids, confirmed ones only when asked, only those of statement lines dated
     * up to $statementLinesUpTo when given, in chunks; a sum of nothing is left out.
     *
     * @param  'bank_statement_line_id'|'journal_line_id'  $column
     * @param  list<string>  $ids
     * @return array<string, Money>
     */
    private static function sums(string $column, array $ids, bool $confirmedOnly, ?CarbonImmutable $statementLinesUpTo = null): array
    {
        $sums = [];
        foreach (IdChunks::of($ids) as $chunk) {
            $rows = DB::table('bank_matches as m')->whereIn('m.'.$column, $chunk)->whereNull('m.voided_at')
                ->when($confirmedOnly, fn (QueryBuilder $query) => $query->where('m.status', MatchStatus::Confirmed->value))
                ->when($statementLinesUpTo !== null, fn (QueryBuilder $query) => $query->join('bank_statement_lines as s', 's.id', '=', 'm.bank_statement_line_id')
                    ->where('s.txn_date', '<=', $statementLinesUpTo?->toDateString()))
                ->groupBy('m.'.$column)->orderBy('m.'.$column)->select('m.'.$column.' as id')->selectRaw('sum(m.amount)::bigint as total')->get();
            foreach ($rows as $row) {
                $fields = get_object_vars($row);
                $id = $fields['id'] ?? null;
                $total = $fields['total'] ?? null;
                if (! is_string($id) || ! is_int($total)) {
                    throw new LogicException('A match total came back without its id or sum.');
                }
                $sums[$id] = Money::chhetrum($total);
            }
        }

        // Chunks come back in the caller's order and the database's order differs from PHP's: one order for every caller.
        ksort($sums, SORT_STRING);

        return $sums;
    }
}
