<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Posting;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRefused;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Queries\ConstraintMode;
use App\Modules\Ledger\Support\LedgerPeriods;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\NotInTransaction;
use App\Platform\Database\Transactions;
use App\Platform\Money\Money;
use App\Platform\Numbering\NumberFormat;
use App\Platform\Numbering\Numbering;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * The Poster (ARCHITECTURE 4.3, design 5.1). Every refusal, and the look for a journal already posted for the
 * source, comes before the journal number is taken, so neither a refusal nor a replay leaves a gap. The locks, in
 * design 5.5's order: the month FOR SHARE (step 7), then the journal counter (step 8), then each line's account
 * FOR SHARE in the lines trigger (step 9). The database checks every invariant again; the balance check is run at
 * the end of each call (ConstraintMode), so a bad journal fails inside it.
 */
final readonly class LedgerPoster implements Poster
{
    /** The system key of 3100 Accumulated surplus, which only an opening journal (or its reversal) posts to (N11). */
    private const string ACCUMULATED_SURPLUS = 'ledger.accumulated_surplus';

    public function __construct(
        private ChartAccounts $chart,
        private LedgerPeriods $periods,
        private Numbering $numbering,
        private Settings $settings,
        private SchoolClock $clock,
    ) {}

    public function post(PostingRequest $request): JournalRef
    {
        return $this->write($request, JournalKind::from($request->kind->value), null, 'Poster::post()');
    }

    public function reverse(JournalRef $journal, ?CarbonImmutable $entryDate, string $reason, string $sourceEvent): JournalRef
    {
        if (! Transactions::inTransaction()) {
            throw NotInTransaction::make('Poster::reverse()');
        }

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

        $mirror = [];
        foreach ($original->lines as $line) {
            $mirror[] = new PostingLine(
                AccountRef::id($line->account_id),
                $line->debit_amount->isPositive() ? Side::Credit : Side::Debit,
                $line->debit_amount->max($line->credit_amount),
                $line->party(),
                $line->memo,
            );
        }

        return $this->write(new PostingRequest(
            $entryDate ?? ($this->periods->isOpen($original->entry_date) ? $original->entry_date : $this->clock->today()),
            __('ledger.reversal.description', ['journal' => $original->journal_no, 'reason' => $reason]),
            $original->source_type,
            $original->source_id,
            $sourceEvent,
            $mirror,
        ), JournalKind::Reversal, $original->id, 'Poster::reverse()');
    }

    private function write(PostingRequest $request, JournalKind $kind, ?string $reversesId, string $caller): JournalRef
    {
        if (! Transactions::inTransaction()) {
            throw NotInTransaction::make($caller);
        }

        $debits = array_filter($request->lines, fn (PostingLine $line): bool => $line->side === Side::Debit);
        if ($debits === [] || count($debits) === count($request->lines)) {
            throw new PostingRefused('ledger.posting_one_sided');
        }

        $accountIds = array_map($this->accountId(...), $request->lines);

        // Only an opening journal carries the old books' surplus, and only the reversal of one takes it back.
        $surplus = $this->chart->idForSystemKey(self::ACCUMULATED_SURPLUS);
        if ($kind === JournalKind::Normal && array_intersect($accountIds, [$surplus]) !== []) {
            throw new PostingRefused('ledger.surplus_opening_only');
        }

        $period = $this->periods->lockOpenPeriod($request->entryDate, $caller);

        $hash = $request->payloadHash();
        $posted = Journal::query()
            ->where('source_type', $request->sourceType)
            ->where('source_id', $request->sourceId)
            ->where('source_event', $request->sourceEvent)
            ->first();
        if ($posted !== null) {
            return $posted->payload_hash === $hash ? self::ref($posted) : throw new PostingRefused('ledger.source_conflict');
        }

        $year = $period->fiscalYear()->firstOrFail()->name;
        $number = NumberFormat::apply($this->settings->string('ledger.journal.format'), $this->numbering->next('journal', $year), ['FY' => $year]);

        $journal = Journal::query()->create([
            'journal_no' => $number,
            'entry_date' => $request->entryDate->toDateString(),
            'fiscal_year_id' => $period->fiscal_year_id,
            'fiscal_period_id' => $period->id,
            'kind' => $kind,
            'description' => $request->description,
            'source_type' => $request->sourceType,
            'source_id' => $request->sourceId,
            'source_event' => $request->sourceEvent,
            'reverses_journal_id' => $reversesId,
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

        ConstraintMode::immediate();
        ConstraintMode::deferred();

        return self::ref($journal);
    }

    private function accountId(PostingLine $line): string
    {
        $account = $line->account;

        return $account->isMapping
            ? $this->chart->idForMapping($account->value) ?? throw new PostingRefused('ledger.mapping_missing')
            : $account->value;
    }

    private static function ref(Journal $journal): JournalRef
    {
        return new JournalRef($journal->id, $journal->journal_no, $journal->entry_date);
    }
}
