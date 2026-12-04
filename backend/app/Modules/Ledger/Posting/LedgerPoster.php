<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Posting;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRefused;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Queries\Schema\JournalTriggers;
use App\Modules\Ledger\Support\PeriodLock;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\ConstraintMode;
use App\Platform\Database\Transactions;
use App\Platform\Database\Violation;
use App\Platform\Money\Money;
use App\Platform\Numbering\Numbering;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;

/**
 * The Poster (ARCHITECTURE 4.3, design 5.1). Every refusal, and the look for a journal already posted for the
 * source, comes before the journal number is taken, so neither a refusal nor a replay leaves a gap. The locks, in
 * design 5.5's order: the month FOR SHARE (step 7), then the journal counter (step 8), then each line's account
 * FOR SHARE in the lines trigger (step 9). The database checks every invariant again; the balance check is run at
 * the end of each call (Platform\Database\ConstraintMode), so a bad journal fails inside it.
 */
final readonly class LedgerPoster implements Poster
{
    /** The indexes a racing caller can lose on: one journal per source event, a journal reversed once. */
    private const string SOURCE_KEY = 'journals_school_id_source_type_source_id_source_event_unique';

    private const string REVERSED_ONCE = 'journals_school_id_reverses_journal_id_unique';

    /** The journal number a year uses once; a changed pattern can repeat an earlier one (`{0}2`, then `1{0}`). */
    private const string NUMBER_ONCE = 'journals_school_id_fiscal_year_id_journal_no_unique';

    public function __construct(
        private ChartAccounts $chart,
        private Periods $periods,
        private Numbering $numbering,
        private SchoolClock $clock,
        private BooksSetup $books,
    ) {}

    public function post(PostingRequest $request): JournalRef
    {
        Transactions::requireTransaction('Poster::post()');

        return $this->write($request, JournalKind::from($request->kind->value), null, 'Poster::post()');
    }

    public function reverse(JournalRef $journal, ?CarbonImmutable $entryDate, string $reason, string $sourceEvent): JournalRef
    {
        Transactions::requireTransaction('Poster::reverse()');

        $reason = trim($reason);
        if ($reason === '') {
            throw new PostingRefused('ledger.reversal.reason_required', 'reason');
        }

        $original = Journal::query()->with('lines')->findOrFail($journal->id);

        if ($original->kind === JournalKind::Reversal) {
            throw new PostingRefused('ledger.reversal_not_reversible');
        }

        $reversal = Journal::query()->where('reverses_journal_id', $original->id)->first();
        if ($reversal !== null) {
            return $reversal->source_event === $sourceEvent ? self::ref($reversal) : throw new PostingRefused('ledger.already_reversed');
        }

        $entryDate ??= $this->periods->isOpen($original->entry_date) ? $original->entry_date : $this->clock->today();
        if ($entryDate->toDateString() < $original->entry_date->toDateString()) {
            throw new PostingRefused('ledger.reversal.before_original', 'entry_date');
        }

        $mirror = [];
        foreach ($original->lines as $line) {
            $isDebit = $line->debit_amount->isPositive();
            $mirror[] = new PostingLine(
                AccountRef::id($line->account_id),
                $isDebit ? Side::Credit : Side::Debit,
                $isDebit ? $line->debit_amount : $line->credit_amount,
                $line->party(),
                $line->memo,
            );
        }

        return $this->write(new PostingRequest(
            $entryDate,
            __('ledger.reversal.description', ['journal' => $original->journal_no, 'reason' => $reason]),
            $original->source_type,
            $original->source_id,
            $sourceEvent,
            $mirror,
        ), JournalKind::Reversal, $original, 'Poster::reverse()');
    }

    /**
     * A manual journal (P18; plan M10), as kind manual: not on the Poster contract, so no other module can post one;
     * only Ledger\Actions\PostManualJournal calls it, after its own checks. A line on a control account (receivable,
     * advance, payable) is refused unless $overrideControl (Review Focus 6: the draft was approved by a holder of
     * ledger.control.override, who is not its maker, with a reason: ruling R1). The rest is post()'s: balanced, dated after the switch-over in an open month, accumulated
     * surplus refused (JournalKind::mayPostSurplus).
     */
    public function postManual(PostingRequest $request, bool $overrideControl): JournalRef
    {
        Transactions::requireTransaction('LedgerPoster::postManual()');

        if (! $overrideControl && LedgerAccount::anyControl($this->accountIds($request->lines))) {
            throw new PostingRefused('ledger.manual.control_account');
        }

        return $this->write($request, JournalKind::Manual, null, 'LedgerPoster::postManual()');
    }

    public function posted(string $sourceType, string $sourceId, string $sourceEvent): ?JournalRef
    {
        $journal = self::journalFor($sourceType, $sourceId, $sourceEvent);

        return $journal === null ? null : self::ref($journal);
    }

    public function postedMany(string $sourceType, array $sourceIds, string $sourceEvent): array
    {
        $found = [];
        foreach (Journal::query()->where('source_type', $sourceType)->whereIn('source_id', $sourceIds)->where('source_event', $sourceEvent)->get() as $journal) {
            $found[$journal->source_id] = self::ref($journal);
        }

        return $found;
    }

    private static function journalFor(string $sourceType, string $sourceId, string $sourceEvent): ?Journal
    {
        return Journal::query()->where('source_type', $sourceType)->where('source_id', $sourceId)->where('source_event', $sourceEvent)->first();
    }

    /** $caller names the public call, for the period lock. */
    private function write(PostingRequest $request, JournalKind $kind, ?Journal $reverses, string $caller): JournalRef
    {
        // The total is the debits; which side is counted cannot be seen, since the lines check refuses at this call
        // any request whose two sides differ, under the same constraint either way, and the one-sided check is symmetric.
        $debits = array_filter($request->lines, fn (PostingLine $line): bool => $line->side === Side::Debit); // @pest-mutate-ignore: IdenticalToNotIdentical
        if ($debits === [] || count($debits) === count($request->lines)) {
            throw new PostingRefused('ledger.posting_one_sided');
        }

        $accountIds = $this->accountIds($request->lines);

        // Only an opening journal carries the old books' surplus, and only the reversal of one takes it back. The
        // operands are uuid strings or null, which compare alike loosely or strictly.
        if (! $kind->mayPostSurplus($reverses?->kind) && in_array($this->chart->idForSystemKey(JournalTriggers::ACCUMULATED_SURPLUS), $accountIds, true)) { // @pest-mutate-ignore: TrueToFalse
            throw new PostingRefused('ledger.surplus_opening_only');
        }

        // D19, design 5.4: nothing is dated before the opening balances; with no switch-over date, Books setup is not
        // complete and nothing posts at all.
        $switchOver = $this->books->switchOverDate() ?? throw new PostingRefused('ledger.books.not_set_up');
        if ($request->entryDate->toDateString() < $switchOver->toDateString()) {
            throw new PostingRefused('ledger.before_switch_over', 'entry_date');
        }

        $period = PeriodLock::open($request->entryDate, $caller);

        $hash = $request->payloadHash();
        $posted = self::journalFor($request->sourceType, $request->sourceId, $request->sourceEvent);
        if ($posted !== null) {
            return $posted->payload_hash === $hash ? self::ref($posted) : throw new PostingRefused('ledger.source_conflict');
        }

        $year = $period->fiscalYear->name;
        $number = $this->numbering->formatted('journal', 'ledger.journal.format', $year);

        $journal = $this->insert([
            'journal_no' => $number->number,
            'journal_seq' => $number->sequence,
            'entry_date' => $request->entryDate->toDateString(),
            'fiscal_year_id' => $period->fiscal_year_id,
            'fiscal_period_id' => $period->id,
            'kind' => $kind,
            'description' => $request->description,
            'source_type' => $request->sourceType,
            'source_id' => $request->sourceId,
            'source_event' => $request->sourceEvent,
            'reverses_journal_id' => $reverses?->id,
            'total_amount' => Money::sum(array_map(fn (PostingLine $line): Money => $line->amount, $debits)),
            'posted_at' => now(),
            'posted_by_user_id' => AccessContext::current()?->userId,
            'payload_hash' => $hash,
        ]);

        foreach ($request->lines as $index => $line) {
            JournalLine::query()->create([
                'journal_id' => $journal->id,
                'line_no' => $index + 1,
                'account_id' => $accountIds[$index],
                'debit_amount' => $line->side === Side::Debit ? $line->amount : Money::zero(),
                'credit_amount' => $line->side === Side::Credit ? $line->amount : Money::zero(),
                'party_kind' => $line->party?->kind,
                'party_id' => $line->party?->id,
                'memo' => $line->memo,
            ]);
        }

        ConstraintMode::check(JournalTriggers::BALANCE);

        return self::ref($journal);
    }

    /**
     * The journal row. A caller that lost a race for the same source key, or to reverse the same journal (its
     * look-first found nothing yet), waits on the unique index and then fails there: a field error to reload by,
     * not a database error. So does a journal number the school's pattern repeats in the year (the rollback hands
     * the same number back, so every retry meets it until the pattern changes). The transaction is aborted by then;
     * the caller's rolls back.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function insert(array $attributes): Journal
    {
        try {
            return Journal::query()->create($attributes);
        } catch (QueryException $e) {
            throw match (true) {
                Violation::is($e, self::SOURCE_KEY, self::REVERSED_ONCE) => new PostingRefused('ledger.posted_meanwhile'),
                Violation::is($e, self::NUMBER_ONCE) => new PostingRefused('ledger.journal_no_taken'),
                default => $e,
            };
        }
    }

    /**
     * Each line's account id, in line order: its mapping resolved (all of them in one read), or its id as given.
     *
     * @param  list<PostingLine>  $lines
     * @return list<string>
     */
    private function accountIds(array $lines): array
    {
        $keys = [];
        foreach ($lines as $line) {
            if ($line->account->isMapping) {
                $keys[] = $line->account->value;
            }
        }
        $mapped = $this->chart->idsForMappings($keys);

        return array_map(fn (PostingLine $line): string => $line->account->isMapping
            ? $mapped[$line->account->value] ?? throw new PostingRefused('ledger.mapping_missing')
            : $line->account->value, $lines);
    }

    private static function ref(Journal $journal): JournalRef
    {
        return new JournalRef($journal->id, $journal->journal_no, $journal->entry_date);
    }
}
