<?php

declare(strict_types=1);

namespace App\Modules\Banking\Support;

use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\MatchStatus;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankLineSetAside;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Queries\LinesInBooks;
use App\Modules\Banking\Queries\MatchReads;
use App\Modules\Ledger\Contracts\MoneyLine;
use App\Modules\Ledger\Contracts\MoneyLines;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\IdChunks;
use App\Platform\Money\Money;
use App\Platform\Reporting\ReportDates;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\RouteAccess;
use App\Platform\Ui\SourceLinks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * What the Reconcile screen and the forms it opens read (design 3.10, 7.2; plan F3b, M3, M4), so no Banking screen
 * reaches the Ledger's contracts itself: a bank's statement lines of a date range in four groups (matched, proposed,
 * matched to a voided entry, unmatched) with what each is matched to; the books' entries on the bank not yet cleared,
 * and apart the voided ones in the range not cleared by their pair (a bounced cheque is matched to those by hand); what
 * is left of the lines and entries picked; and, for a form opened from a line, the line if it may still be matched and
 * the new document's entry on the bank.
 *
 * Two different amounts (MatchReads): an entry is cleared by confirmed matches only, but what it can still be matched
 * for is its amount less every unvoided match (proposals too), as MatchByHand counts it; the screen offers the second.
 *
 * @phpstan-type MatchRow array{id: string, entry: string, amount: string, proposed: bool, stale: bool, waiting: bool, link: array{url: string, label: string}|null}
 * @phpstan-type LineRow array{id: string, date: string, description: string, reference: string, in: string, out: string, remaining: string, matches: list<MatchRow>, creates: list<array{url: string, label: string}>, aside: array{id: string, note: string}|null, mayAside: bool}
 * @phpstan-type EntryRow array{id: string, date: string, journal: string, description: string, in: string, out: string, uncleared: string, available: string, pickable: bool, inPlay: bool, link: array{url: string, label: string}|null}
 */
final readonly class ReconcileLines
{
    public function __construct(
        private MatchReads $reads,
        private MoneyLines $moneyLines,
        private SourceLinks $sourceLinks,
        private BankLineLinks $bankLineLinks,
        private RouteAccess $routes,
        private CurrentSchool $current,
        private LinesInBooks $inBooks,
    ) {}

    /**
     * $bank's statement lines dated $from to $to, earliest first, grouped: before the books (dated before the switch-over:
     * outside the books, LinesInBooks, shown apart with nothing to do), set aside (with who, when and why, and its
     * set-aside's id to undo it), matched (wholly, by confirmed matches),
     * proposed (a proposal waits on it), stale (matched to an entry voided since: M3, it stays out of matching until
     * that match is voided) and unmatched (something is left of it). An unmatched line carries the forms that create
     * its missing entry when $mayReconcile: Banking's bank charge or interest and transfer (matched after their Save),
     * and the other modules' (BankLineLinks), and may be set aside (`mayAside`) when nothing is matched to it.
     *
     * @return array{matched: list<LineRow>, proposed: list<LineRow>, stale: list<LineRow>, unmatched: list<LineRow>, before_books: list<LineRow>, set_aside: list<LineRow>}
     */
    public function statementLines(BankAccount $bank, CarbonImmutable $from, CarbonImmutable $to, bool $mayReconcile): array
    {
        $lines = BankStatementLine::query()->where('bank_account_id', $bank->id)
            ->whereBetween('txn_date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('txn_date')->orderBy('line_no')->orderBy('id')->get()->values()->all();
        $matches = [];
        foreach (IdChunks::of(array_values(array_map(fn (BankStatementLine $line): string => $line->id, $lines))) as $chunk) {
            foreach (BankMatch::query()->whereIn('bank_statement_line_id', $chunk)->whereNull('voided_at')->orderBy('created_at')->orderBy('id')->get() as $match) {
                $matches[$match->bank_statement_line_id][] = $match;
            }
        }
        $stale = [];
        // Only the range's matches are asked about, never the bank's whole history (plan F4); their entries as that read
        // them (phase F cleanup 7).
        ['stale' => $staleMatches, 'lines' => $entries] = $this->reads->staleAmong(array_merge([], ...array_values($matches)));
        foreach ($staleMatches as $match) {
            $stale[$match->id] = true;
        }
        $links = $this->links($entries);
        $waiting = $this->waitingForPair($staleMatches, $entries);

        $asides = $this->inBooks->setAsideOf(array_values(array_map(fn (BankStatementLine $line): string => $line->id, $lines)));
        $switchOver = $this->inBooks->switchOver();
        $groups = ['matched' => [], 'proposed' => [], 'stale' => [], 'unmatched' => [], 'before_books' => [], 'set_aside' => []];
        foreach ($lines as $line) {
            $on = $matches[$line->id] ?? [];
            $remaining = $line->amount()->minusAllowingNegative(Money::sum(array_map(fn (BankMatch $match): Money => $match->amount, $on)));
            $group = match (true) {
                LinesInBooks::before($line, $switchOver) => 'before_books',
                isset($asides[$line->id]) => 'set_aside',
                array_any($on, fn (BankMatch $match): bool => isset($stale[$match->id])) => 'stale',
                array_any($on, fn (BankMatch $match): bool => $match->status === MatchStatus::Proposed) => 'proposed',
                $remaining->isPositive() => 'unmatched',
                default => 'matched',
            };
            $groups[$group][] = [
                'id' => $line->id,
                'date' => ReportDates::dayText($line->txn_date),
                'description' => $line->description,
                'reference' => $line->reference ?? '',
                'in' => $line->money_in_amount->isZero() ? '' : $line->money_in_amount->format(),
                'out' => $line->money_out_amount->isZero() ? '' : $line->money_out_amount->format(),
                'remaining' => $remaining->format(),
                'matches' => array_map(fn (BankMatch $match): array => self::matchRow($match, $entries[$match->journal_line_id] ?? null, isset($stale[$match->id]), isset($waiting[$match->id]), $links), $on),
                'creates' => $group === 'unmatched' && $mayReconcile ? $this->creates($bank, $line, $remaining) : [],
                'aside' => isset($asides[$line->id]) ? ['id' => $asides[$line->id]->id, 'note' => self::asideNote($asides[$line->id])] : null,
                'mayAside' => $group === 'unmatched' && $mayReconcile && $on === [],
            ];
        }

        return $groups;
    }

    /**
     * Of $stale (stale matches, with their entries $entries), those whose entry's pair still has something to match
     * (F3b review M7): the match may be the right half of a bounced cheque, waiting for the other half to be matched,
     * not one to undo. As a set of match ids.
     *
     * @param  list<BankMatch>  $stale
     * @param  array<string, MoneyLine>  $entries
     * @return array<string, true>
     */
    private function waitingForPair(array $stale, array $entries): array
    {
        $partners = [];
        foreach ($stale as $match) {
            $entry = $entries[$match->journal_line_id] ?? null;
            if ($entry?->partnerId !== null) {
                $partners[$match->id] = $entry;
            }
        }
        $taken = $this->reads->takenAmount(array_values(array_unique(array_map(fn (MoneyLine $entry): string => (string) $entry->partnerId, $partners))));
        $waiting = [];
        foreach ($partners as $matchId => $entry) {
            // A partner is its line's mirror, of the same amount.
            if ($entry->amount->minusAllowingNegative($taken[(string) $entry->partnerId] ?? Money::zero())->isPositive()) {
                $waiting[$matchId] = true;
            }
        }

        return $waiting;
    }

    /** Who set a line aside, when, and why, as the screen says it. */
    private static function asideNote(BankLineSetAside $aside): string
    {
        return (string) __('banking.set_aside.note', [
            'name' => $aside->setAsideBy->display_name,
            'date' => ReportDates::dayText(ReportDates::calendarDay($aside->set_aside_at)),
            'reason' => $aside->reason,
        ]);
    }

    /**
     * The books' side for $bank: every entry dated up to $to not wholly cleared (`entries`; $uncleared, as
     * MatchReads::unclearedLines($bank, $to) reads them, when a caller has read them already), and apart the voided
     * entries dated $from to $to that their pair does not clear (`voided`: a bounced cheque's deposit and bounce are
     * matched to those), each with what it can still be matched for. A voided entry is `inPlay` when it or its pair
     * has a match standing; the screen folds the others away (F3b review M4: most voids never reached the bank).
     *
     * @param  list<array{line: MoneyLine, uncleared: Money}>|null  $uncleared
     * @return array{entries: list<EntryRow>, voided: list<EntryRow>}
     */
    public function entries(BankAccount $bank, CarbonImmutable $from, CarbonImmutable $to, ?array $uncleared = null): array
    {
        $open = [];
        foreach ($uncleared ?? $this->reads->unclearedLines($bank, $to) as ['line' => $line, 'uncleared' => $left]) {
            $open[] = [$line, $left];
        }
        $cancelled = array_values(array_filter($this->moneyLines->on($bank->ledger_account_id, $from, $to), fn (MoneyLine $line): bool => $line->cancelled && ! $line->opening));
        $cleared = $this->reads->clearedAmount(array_map(fn (MoneyLine $line): string => $line->id, $cancelled));
        $voided = [];
        foreach ($cancelled as $line) {
            $uncleared = $line->amount->minusAllowingNegative($cleared[$line->id] ?? Money::zero());
            if ($uncleared->isPositive()) {
                $voided[] = [$line, $uncleared];
            }
        }

        $taken = $this->reads->takenAmount(array_values(array_unique([
            ...array_map(fn (array $pair): string => $pair[0]->id, [...$open, ...$voided]),
            ...array_map(fn (array $pair): string => (string) $pair[0]->partnerId, array_filter($voided, fn (array $pair): bool => $pair[0]->partnerId !== null)),
        ])));
        $links = $this->links(array_map(fn (array $pair): MoneyLine => $pair[0], [...$open, ...$voided]));

        return [
            'entries' => array_map(fn (array $pair): array => self::entryRow($pair[0], $pair[1], $taken, $links), $open),
            'voided' => array_map(fn (array $pair): array => self::entryRow($pair[0], $pair[1], $taken, $links), $voided),
        ];
    }

    /**
     * The source links of $entries' documents, in one pass (SourceLinks::forMany(), phase F cleanup 3).
     *
     * @param  array<array-key, MoneyLine>  $entries
     * @return array<string, array{url: string, label: string}>
     */
    private function links(array $entries): array
    {
        return $this->sourceLinks->forMany(array_values(array_map(fn (MoneyLine $line): array => [$line->sourceType, $line->sourceId], $entries)));
    }

    /**
     * An entry as the screen lists it: what it can still be matched for is its amount less $taken of it; its source
     * link from $links (links()).
     *
     * @param  array<string, Money>  $taken
     * @param  array<string, array{url: string, label: string}>  $links
     * @return EntryRow
     */
    private static function entryRow(MoneyLine $line, Money $uncleared, array $taken, array $links): array
    {
        $available = $line->amount->minusAllowingNegative($taken[$line->id] ?? Money::zero());

        return [
            'id' => $line->id,
            'date' => ReportDates::dayText($line->entryDate),
            'journal' => $line->journalNo,
            'description' => $line->description,
            'in' => $line->side === Side::Debit ? $line->amount->format() : '',
            'out' => $line->side === Side::Credit ? $line->amount->format() : '',
            'uncleared' => $uncleared->format(),
            'available' => $available->isPositive() ? $available->format() : Money::zero()->format(),
            'pickable' => $available->isPositive(),
            'inPlay' => isset($taken[$line->id]) || ($line->partnerId !== null && isset($taken[$line->partnerId])),
            'link' => $links[SourceLinks::key($line->sourceType, $line->sourceId)] ?? null,
        ];
    }

    /**
     * What each of $lineIds that is a statement line of $bank in the books (LinesInBooks) has left to match, by id; any
     * other id is left out.
     *
     * @param  list<string>  $lineIds
     * @return array<string, Money>
     */
    public function linesLeft(BankAccount $bank, array $lineIds): array
    {
        $query = BankStatementLine::query()->where('bank_account_id', $bank->id)->whereKey(array_values(array_filter($lineIds, Str::isUuid(...))));
        $this->inBooks->scope($query);
        $lines = $query->get()->values()->all();
        $taken = $this->reads->matchedAmount(array_values(array_map(fn (BankStatementLine $line): string => $line->id, $lines)));
        $left = [];
        foreach ($lines as $line) {
            $left[$line->id] = $line->amount()->minusAllowingNegative($taken[$line->id] ?? Money::zero());
        }

        return $left;
    }

    /**
     * What each of $entryIds that is an entry on $bank's ledger account (not the opening balance) can still be matched
     * for, by id; any other id is left out.
     *
     * @param  list<string>  $entryIds
     * @return array<string, Money>
     */
    public function entriesLeft(BankAccount $bank, array $entryIds): array
    {
        $entries = array_filter($this->moneyLines->byIds($entryIds), fn (MoneyLine $line): bool => $line->accountId === $bank->ledger_account_id && ! $line->opening);
        $taken = $this->reads->takenAmount(array_keys($entries));
        $left = [];
        foreach ($entries as $id => $entry) {
            $left[$id] = $entry->amount->minusAllowingNegative($taken[$id] ?? Money::zero());
        }

        return $left;
    }

    /**
     * The statement line $id that a form opened from it ("Create the missing entry") may fill itself from and match
     * after its Save: a line of a live bank of the school with something left and no stale match, for a signed-in user
     * who may reconcile; null otherwise. With what is left of it and its bank's ledger account id.
     *
     * @param  array<string, string>  $liveBanks  ledger account id => name (BankingAccounts::banks())
     * @return array{line: BankStatementLine, left: Money, bank: string}|null
     */
    public function openLine(string $id, array $liveBanks): ?array
    {
        ['line' => $line, 'bank' => $bank] = $this->lineOf($id, $liveBanks) ?? ['line' => null, 'bank' => null];
        if ($line === null || $bank === null || $this->reads->staleLines([$line->id]) !== []) {
            return null;
        }
        $left = $this->leftOf($bank, $line);

        return $left->isPositive() ? ['line' => $line, 'left' => $left, 'bank' => $bank->ledger_account_id] : null;
    }

    /**
     * The statement line $id when it is one a form opened from it may no longer record from (live re-test N9): a line
     * of a live bank in the books, for a signed-in user who may reconcile, that is set aside or has nothing left to
     * match. Null otherwise (open, before the books, or no line this user may reconcile).
     *
     * @param  array<string, string>  $liveBanks  ledger account id => name (BankingAccounts::banks())
     */
    public function doneLine(string $id, array $liveBanks): ?BankStatementLine
    {
        ['line' => $line, 'bank' => $bank] = $this->lineOf($id, $liveBanks) ?? ['line' => null, 'bank' => null];
        if ($line === null || $bank === null || $this->inBooks->beforeBooks($line)) {
            return null;
        }

        // A line set aside is outside linesLeft(): nothing left of it.
        return $this->leftOf($bank, $line)->isPositive() ? null : $line;
    }

    /**
     * The statement line $id and its bank, when the signed-in user may reconcile and it is of one of $liveBanks; null
     * otherwise (no such line in the school, or not a UUID).
     *
     * @param  array<string, string>  $liveBanks
     * @return array{line: BankStatementLine, bank: BankAccount}|null
     */
    public function lineOf(string $id, array $liveBanks): ?array
    {
        if (! Str::isUuid($id) || AccessContext::current()?->can(BankingPermission::RECONCILE) !== true) {
            return null;
        }
        $line = BankStatementLine::query()->with('bankAccount')->find($id);
        $bank = $line?->bankAccount;

        return $line !== null && $bank !== null && array_key_exists($bank->ledger_account_id, $liveBanks) ? ['line' => $line, 'bank' => $bank] : null;
    }

    /** What is left of $line, of $bank, to match (nothing when it is set aside or before the books: linesLeft()). */
    private function leftOf(BankAccount $bank, BankStatementLine $line): Money
    {
        return $this->linesLeft($bank, [$line->id])[$line->id] ?? Money::zero();
    }

    /**
     * Which of $liveBanks (ledger account id => name, BankingAccounts::banks()) other than $line's own holds the live
     * entry of the document $sourceType $sourceId entered on $entryDate (live re-test N1: a payment from a line recorded on
     * another bank is on that bank's Reconcile screen); its name, or null when none does (cash, or not found).
     *
     * @param  array<string, string>  $liveBanks
     */
    public function otherBankOf(BankStatementLine $line, string $sourceType, string $sourceId, CarbonImmutable $entryDate, array $liveBanks): ?string
    {
        $own = $line->bankAccount()->firstOrFail()->ledger_account_id;
        foreach ($liveBanks as $accountId => $name) {
            if ($accountId === $own) {
                continue;
            }
            foreach ($this->moneyLines->on($accountId, $entryDate, $entryDate) as $entry) {
                if ($entry->sourceType === $sourceType && $entry->sourceId === $sourceId && ! $entry->cancelled) {
                    return $name;
                }
            }
        }

        return null;
    }

    /**
     * The entry on $line's bank of the document $sourceType $sourceId just recorded with entry date $entryDate, on the
     * line's side: its id, the share of it to match to the line (the smaller of what is left of each), what is left of
     * the line and of the entry, and the status of a match of the two that already stands (a double submit), null when none does. Null
     * when the document has no such entry (the clerk chose other accounts, or the other direction).
     *
     * @return array{id: string, share: Money, lineLeft: Money, entryLeft: Money, standing: MatchStatus|null}|null
     */
    public function newEntry(BankStatementLine $line, string $sourceType, string $sourceId, CarbonImmutable $entryDate): ?array
    {
        $bank = $line->bankAccount()->firstOrFail();
        $found = array_values(array_filter(
            $this->moneyLines->on($bank->ledger_account_id, $entryDate, $entryDate),
            fn (MoneyLine $entry): bool => $entry->sourceType === $sourceType && $entry->sourceId === $sourceId && ! $entry->cancelled && $entry->side->value === $line->side(),
        ));
        if (count($found) !== 1) {
            return null;
        }
        $entry = $found[0];
        $lineLeft = $this->linesLeft($bank, [$line->id])[$line->id] ?? Money::zero();
        $entryLeft = $this->entriesLeft($bank, [$entry->id])[$entry->id] ?? Money::zero();

        return ['id' => $entry->id, 'share' => $lineLeft->compare($entryLeft) < 0 ? $lineLeft : $entryLeft, 'lineLeft' => $lineLeft, 'entryLeft' => $entryLeft, 'standing' => $this->reads->standingStatus($line->id, $entry->id)];
    }

    /**
     * A match as the screen lists it under its line: the entry (journal number, day, what it says), the amount, whether
     * it is a proposal or stale (and, stale, whether it waits for its entry's pair to be matched: waitingForPair()), and
     * the entry's source link (from $links, links()).
     *
     * @param  array<string, array{url: string, label: string}>  $links
     * @return MatchRow
     */
    private static function matchRow(BankMatch $match, ?MoneyLine $entry, bool $stale, bool $waiting, array $links): array
    {
        return [
            'id' => $match->id,
            'entry' => $entry === null ? '' : $entry->journalNo.' · '.ReportDates::dayText($entry->entryDate).' · '.$entry->description,
            'amount' => $match->amount->format(),
            'proposed' => $match->status === MatchStatus::Proposed,
            'stale' => $stale,
            'waiting' => $waiting,
            'link' => $entry === null ? null : $links[SourceLinks::key($entry->sourceType, $entry->sourceId)] ?? null,
        ];
    }

    /**
     * The forms that create $line's missing entry: Banking's bank charge or interest and transfer, each when the viewer
     * may open it, then the other modules' for the line's direction (BankLineLinks), all filled from what is left of it.
     *
     * @return list<array{url: string, label: string}>
     */
    private function creates(BankAccount $bank, BankStatementLine $line, Money $left): array
    {
        $school = $this->current->require();
        $links = [];
        foreach (['banking.adjustments.create' => 'banking.reconcile.create_charge', 'banking.transfers.create' => 'banking.reconcile.create_transfer'] as $route => $label) {
            if ($this->routes->mayOpen($route)) {
                $links[] = ['url' => route($route, ['school' => $school, 'line' => $line->id]), 'label' => (string) __($label)];
            }
        }

        return [...$links, ...$this->bankLineLinks->for($line->money_in_amount->isPositive() ? 'in' : 'out', [
            'line' => $line->id,
            'amount' => $left->formatPlain(),
            'date' => $line->txn_date->toDateString(),
            'reference' => $line->reference,
            'account' => $bank->ledger_account_id,
        ])];
    }
}
