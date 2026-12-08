<?php

declare(strict_types=1);

namespace App\Modules\Banking\Queries;

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\Calculation\ReconciliationFigures;
use App\Modules\Banking\MatchStatus;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankLineSetAside;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Models\BankReconciliation;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\MoneyLine;
use App\Modules\Ledger\Contracts\MoneyLines;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Database\IdChunks;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A bank's reconciliation as of a day (design 3.10; plan F4, M3), read in the current school: what the books and the
 * statement each hold that the other does not yet, the statement's balance, the figures, and the reconciliations
 * completed. Plain reads: nothing here writes or locks (a report reads it inside a read-only snapshot).
 *
 * Everything is as of the day (ruling F4-1):
 * - A match counts as of the day when it is confirmed and unvoided, not stale, and both its statement line and its
 *   entry are dated on or before the day. A cheque paid in November and presented on 2 December is uncleared as of
 *   30 November, even though it is matched now; a bank charge of 30 November that the books took on 1 December is
 *   the statement's item as of 30 November.
 * - An entry of the books' opening counts as cleared (no statement shows it, L4).
 * - A voided document's entry and its reversal clear each other from the reversal's day (MoneyLine::$cancelledOn):
 *   before that day the original is an ordinary uncleared entry, its stale match counting for nothing. A pair both
 *   wholly matched (a bounced cheque, MatchReads::pairsMatched()) is cleared by its own matches, each line as of its
 *   statement line's day.
 *
 * @phpstan-type Uncleared array{line: MoneyLine, uncleared: Money}
 * @phpstan-type Unmatched array{line: BankStatementLine, remaining: Money}
 * @phpstan-type Figures array{ledger: Money, uncleared_in: Money, uncleared_out: Money, statement: Money, statement_sign: BalanceSign, unmatched_in: Money, unmatched_out: Money, adjusted_ledger: Money, adjusted_statement: Money, difference: Money, difference_sign: int}
 */
final readonly class ReconciliationReads
{
    public function __construct(private MatchReads $reads, private MoneyLines $moneyLines, private AccountTotals $totals, private LinesInBooks $inBooks) {}

    /**
     * As of $asOf: the books' entries on $bank not yet cleared (each with what is not), in posting order, and the
     * statement lines dated up to the day not yet in the books (each with what is left), earliest first. $stale is the
     * bank's stale matches up to the day (MatchReads::staleMatches($bank, $asOf)) and $uncleared the entries, each read
     * here unless given (a caller that has read them for something else passes them: phase F cleanup 2).
     *
     * @param  list<BankMatch>|null  $stale
     * @param  list<Uncleared>|null  $uncleared
     * @return array{uncleared: list<Uncleared>, unmatched: list<Unmatched>}
     */
    public function items(BankAccount $bank, CarbonImmutable $asOf, ?array $stale = null, ?array $uncleared = null): array
    {
        return ['uncleared' => $uncleared ?? $this->uncleared($bank, $asOf)['as_of'], 'unmatched' => $this->unmatched($bank, $asOf, $stale)];
    }

    /**
     * In one walk of the books (MatchReads::moneyLinesUpTo()): the entries on $bank dated up to $asOf not yet cleared as
     * of the day (items()), and those not wholly cleared now, whatever day their matches' lines are of
     * (MatchReads::unclearedLines(), what the Reconcile screen lists to match). The two differ only in the as-of rule
     * (F4-1), so the screen asks both of one walk (phase F cleanup 2).
     *
     * @return array{as_of: list<Uncleared>, now: list<Uncleared>}
     */
    public function unclearedNowAndAsOf(BankAccount $bank, CarbonImmutable $asOf): array
    {
        return $this->uncleared($bank, $asOf, now: true);
    }

    /**
     * The figures of $bank's reconciliation as of $asOf against a statement balance of $statement (signed): the books'
     * balance as of the day (AccountTotals), the items' totals each way, and ReconciliationFigures.
     *
     * @param  array{uncleared: list<Uncleared>, unmatched: list<Unmatched>}|null  $items  items(), when read already
     * @return Figures
     */
    public function figures(BankAccount $bank, CarbonImmutable $asOf, Money $statement, ?array $items = null): array
    {
        $items ??= $this->items($bank, $asOf);
        $ledger = $this->totals->balance($bank->ledger_account_id, $asOf);
        $in = Money::sum(array_map(fn (array $item): Money => $item['line']->side === Side::Debit ? $item['uncleared'] : Money::zero(), $items['uncleared']));
        $out = Money::sum(array_map(fn (array $item): Money => $item['line']->side === Side::Credit ? $item['uncleared'] : Money::zero(), $items['uncleared']));
        $statementIn = Money::sum(array_map(fn (array $item): Money => $item['line']->money_in_amount->isPositive() ? $item['remaining'] : Money::zero(), $items['unmatched']));
        $statementOut = Money::sum(array_map(fn (array $item): Money => $item['line']->money_out_amount->isPositive() ? $item['remaining'] : Money::zero(), $items['unmatched']));
        $sign = BalanceSign::of($statement);

        return [
            'ledger' => $ledger,
            'uncleared_in' => $in,
            'uncleared_out' => $out,
            'statement' => $statement,
            'statement_sign' => $sign,
            'unmatched_in' => $statementIn,
            'unmatched_out' => $statementOut,
            ...ReconciliationFigures::of($ledger, $in, $out, $statement->abs(), $sign, $statementIn, $statementOut),
        ];
    }

    /** The statement of $bank whose period ends on $day, the latest imported when there are several; null when none. */
    public function endingOn(BankAccount $bank, CarbonImmutable $day): ?BankStatement
    {
        return BankStatement::query()->where('bank_account_id', $bank->id)->where('period_to', $day->toDateString())
            ->orderByDesc('imported_at')->orderByDesc('id')->first();
    }

    /**
     * The days $bank's statements end on, latest first, each once: the days a reconciliation can be completed as of.
     *
     * @return list<CarbonImmutable>
     */
    public function endDays(BankAccount $bank): array
    {
        $days = [];
        foreach (DB::table('bank_statements')->where('bank_account_id', $bank->id)->distinct()->orderByDesc('period_to')->pluck('period_to') as $day) {
            $days[] = CarbonImmutable::parse(is_string($day) ? $day : throw new LogicException('A statement came back without its last day.'), 'UTC');
        }

        return $days;
    }

    /**
     * $bank's statement balance at the end of $day, signed (below nothing when overdrawn): the closing balance of the
     * latest statement ending on or before the day, plus the lines dated after it up to the day; or, before any statement
     * ends, the opening balance of the first that has begun, plus its lines up to the day. The lines added leave out
     * those set aside (re-review minor 1). Null when no statement has begun by then.
     */
    public function statementBalance(BankAccount $bank, CarbonImmutable $day): ?Money
    {
        $last = BankStatement::query()->where('bank_account_id', $bank->id)->where('period_to', '<=', $day->toDateString())
            ->orderByDesc('period_to')->orderByDesc('imported_at')->orderByDesc('id')->first();
        if ($last !== null) {
            return $last->closing_sign->signed($last->closing_balance_amount)->plus(self::netOf($bank, $last->period_to->addDay(), $day));
        }
        $first = BankStatement::query()->where('bank_account_id', $bank->id)->where('period_from', '<=', $day->toDateString())
            ->orderBy('period_from')->orderBy('imported_at')->orderBy('id')->first();

        if ($first === null) {
            return null;
        }

        return $first->opening_sign->signed($first->opening_balance_amount)->plus(self::netOf($bank, $first->period_from, $day));
    }

    /**
     * Whether $day falls in a gap between $bank's statements (Phase F review m4): none covers it, yet one begins after
     * it. statementBalance() then gives the last closing balance before the gap, which says nothing of the gap's own
     * movements, so a report says no statement covers the day instead. A day after the last statement is no gap.
     */
    public function inGap(BankAccount $bank, CarbonImmutable $day): bool
    {
        $statements = BankStatement::query()->where('bank_account_id', $bank->id);
        $date = $day->toDateString();

        return ! (clone $statements)->where('period_from', '<=', $date)->where('period_to', '>=', $date)->exists()
            && (clone $statements)->where('period_from', '>', $date)->exists();
    }

    /** Whether a statement line of $bank in the books (LinesInBooks) dated up to $day has something no unvoided match takes. */
    public function anyUnmatched(BankAccount $bank, CarbonImmutable $day): bool
    {
        return $this->reads->anyOpenUpTo($bank, $day);
    }

    /**
     * The statement lines of $bank dated up to $asOf set aside now (LinesInBooks: out of the figures), earliest first,
     * each with its set-aside (the unmatched items report lists them, so the principal sees every one).
     *
     * @return list<array{line: BankStatementLine, aside: BankLineSetAside}>
     */
    public function setAside(BankAccount $bank, CarbonImmutable $asOf): array
    {
        $lines = BankStatementLine::query()->where('bank_account_id', $bank->id)->where('txn_date', '<=', $asOf->toDateString())
            ->whereIn('id', BankLineSetAside::query()->select('bank_statement_line_id')->where('bank_account_id', $bank->id)->whereNull('voided_at'))
            ->orderBy('txn_date')->orderBy('line_no')->orderBy('id')->get()->all();
        $asides = $this->inBooks->setAsideOf(array_values(array_map(fn (BankStatementLine $line): string => $line->id, $lines)));
        $found = [];
        foreach ($lines as $line) {
            $found[] = ['line' => $line, 'aside' => $asides[$line->id] ?? throw new LogicException('A line set aside came back without its set-aside.')];
        }

        return $found;
    }

    /** Whether a proposal waits on a statement line of $bank dated up to $day. */
    public function anyProposed(BankAccount $bank, CarbonImmutable $day): bool
    {
        return BankMatch::query()->where('bank_account_id', $bank->id)->whereNull('voided_at')->where('status', MatchStatus::Proposed->value)
            ->whereIn('bank_statement_line_id', BankStatementLine::query()->select('id')->where('bank_account_id', $bank->id)->where('txn_date', '<=', $day->toDateString()))
            ->exists();
    }

    /** The reconciliation of $bank as of $day that stands: the latest completed; null when none. */
    public function standing(BankAccount $bank, CarbonImmutable $day): ?BankReconciliation
    {
        return BankReconciliation::query()->where('bank_account_id', $bank->id)->where('as_of', $day->toDateString())
            ->orderByDesc('completed_at')->orderByDesc('id')->first();
    }

    /** $bank's reconciliation of the latest day completed (the latest completed for that day); null when none. */
    public function latest(BankAccount $bank): ?BankReconciliation
    {
        return BankReconciliation::query()->where('bank_account_id', $bank->id)
            ->orderByDesc('as_of')->orderByDesc('completed_at')->orderByDesc('id')->first();
    }

    /**
     * The books' entries on $bank dated up to $asOf not yet cleared as of the day, in posting order, a window of the
     * books at a time (MatchReads::moneyLinesUpTo()); and, when $now, of each window those not wholly cleared now too
     * (MatchReads::unclearedOf()).
     *
     * @return array{as_of: list<Uncleared>, now: list<Uncleared>}
     */
    private function uncleared(BankAccount $bank, CarbonImmutable $asOf, bool $now = false): array
    {
        $open = [];
        $openNow = [];
        foreach ($this->reads->moneyLinesUpTo($bank, $asOf) as $window) {
            if ($now) {
                $openNow = [...$openNow, ...$this->reads->unclearedOf($window)];
            }
            $lines = [];
            foreach ($window as $line) {
                if (! $line->opening) {
                    $lines[$line->id] = $line;
                }
            }
            $pairs = $this->reads->pairsMatched($lines);
            $cleared = $this->reads->clearedAsOf(array_keys($lines), $asOf);
            foreach ($lines as $line) {
                if ($line->cancelled && ! isset($pairs[$line->id])) {
                    // Cleared with its partner from the reversal's day; before it, an ordinary entry no match clears.
                    $uncleared = $line->cancelledOn !== null && $line->cancelledOn->lessThanOrEqualTo($asOf) ? Money::zero() : $line->amount;
                } else {
                    $uncleared = $line->amount->minusAllowingNegative($cleared[$line->id] ?? Money::zero());
                }
                if ($uncleared->isPositive()) {
                    $open[] = ['line' => $line, 'uncleared' => $uncleared];
                }
            }
        }

        return ['as_of' => $open, 'now' => $openNow];
    }

    /**
     * The statement lines of $bank in the books (LinesInBooks) dated up to $asOf not wholly matched as of the day,
     * earliest first. In the
     * database: what confirmed, unvoided matches leave of each line; then what does not count of those matches as of
     * the day is given back to its line: a stale match ($stale, as items() takes it), and a match to an entry dated after
     * the day.
     *
     * @param  list<BankMatch>|null  $stale
     * @return list<Unmatched>
     */
    private function unmatched(BankAccount $bank, CarbonImmutable $asOf, ?array $stale): array
    {
        $day = $asOf->toDateString();
        $notCounted = [];
        foreach ($stale ?? $this->reads->staleMatches($bank, $asOf) as $match) {
            if ($match->status === MatchStatus::Confirmed) {
                $notCounted[$match->id] = $match;
            }
        }
        $later = array_map(fn (MoneyLine $line): string => $line->id, $this->moneyLines->on($bank->ledger_account_id, $asOf->addDay(), $asOf->addYears(100)));
        foreach (IdChunks::of($later) as $chunk) {
            $matches = BankMatch::query()->where('bank_account_id', $bank->id)->whereIn('journal_line_id', $chunk)->whereNull('voided_at')
                ->where('status', MatchStatus::Confirmed->value)
                ->whereIn('bank_statement_line_id', BankStatementLine::query()->select('id')->where('bank_account_id', $bank->id)->where('txn_date', '<=', $day))
                ->get();
            foreach ($matches as $match) {
                $notCounted[$match->id] = $match;
            }
        }
        $givenBack = [];
        foreach ($notCounted as $match) {
            $givenBack[$match->bank_statement_line_id] = ($givenBack[$match->bank_statement_line_id] ?? Money::zero())->plus($match->amount);
        }

        $query = MatchReads::withTaken($bank, confirmedOnly: true)
            ->where('bank_statement_lines.txn_date', '<=', $day)
            ->where(fn ($query) => $query->whereRaw(MatchReads::NOT_WHOLLY_TAKEN)->orWhereIn('bank_statement_lines.id', array_keys($givenBack)));
        $this->inBooks->scope($query);
        $lines = $query
            ->orderBy('bank_statement_lines.txn_date')->orderBy('bank_statement_lines.line_no')->orderBy('bank_statement_lines.id')
            ->get();

        $open = [];
        foreach ($lines as $line) {
            $remaining = $line->amount()->minusAllowingNegative(MatchReads::takenOf($line))->plus($givenBack[$line->id] ?? Money::zero());
            if ($remaining->isPositive()) {
                $open[] = ['line' => $line, 'remaining' => $remaining];
            }
        }

        return $open;
    }

    /** What $bank's statement lines dated $from to $to moved, money in less money out (signed), the lines set aside left out. */
    private static function netOf(BankAccount $bank, CarbonImmutable $from, CarbonImmutable $to): Money
    {
        if ($from->greaterThan($to)) {
            return Money::zero();
        }
        $lines = DB::table('bank_statement_lines')->where('bank_account_id', $bank->id)
            ->whereBetween('txn_date', [$from->toDateString(), $to->toDateString()]);
        // A line set aside moved nothing (a doubled line); a line before the switch-over is still the bank's movement.
        LinesInBooks::notSetAside($lines);
        $net = $lines->selectRaw('coalesce(sum(money_in_amount - money_out_amount), 0)::bigint as net')->value('net');

        return Money::chhetrum(is_int($net) ? $net : throw new LogicException('The statement lines came back without their sum.'));
    }
}
