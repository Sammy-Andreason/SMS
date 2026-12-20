<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Postings for the ledger tests, in the current school with the standard chart (booksOf). */
final class Postings
{
    /** A line on the account with $code (looked up now), or on a mapping key when $code holds a dot. */
    public static function line(string $code, Side $side, int $chhetrum, ?string $studentId = null, ?string $memo = null): PostingLine
    {
        return new PostingLine(
            str_contains($code, '.') ? AccountRef::mapping($code) : AccountRef::id(LedgerChart::account($code)->id),
            $side,
            Money::chhetrum($chhetrum),
            $studentId === null ? null : new PartyRef(PartyKind::Student, $studentId),
            $memo,
        );
    }

    /**
     * A request of `tests.source` with $lines, dated $date, its own source id unless given.
     *
     * @param  list<PostingLine>  $lines
     */
    public static function request(array $lines, string $date = '2027-01-15', ?string $sourceId = null, string $event = 'recorded', PostingKind $kind = PostingKind::Normal, string $description = 'A test posting'): PostingRequest
    {
        return new PostingRequest(CarbonImmutable::parse($date), $description, 'tests.source', $sourceId ?? (string) Str::uuid7(), $event, $lines, $kind);
    }

    /** $chhetrum of tuition charged to $studentId: Fees receivable (by its mapping) against 4010 Tuition fees. */
    public static function charge(string $studentId, int $chhetrum, string $date = '2027-01-15', ?string $sourceId = null): PostingRequest
    {
        return self::request([
            self::line('fees.receivable', Side::Debit, $chhetrum, $studentId),
            self::line('4010', Side::Credit, $chhetrum),
        ], $date, $sourceId);
    }

    /**
     * A journal written round the Poster in $period, as the tests that probe the database and ledger:verify need:
     * its lines given as [account code, debit, credit] (each with an optional party: [code, debit, credit, student
     * id]), its total their debits unless $attributes say otherwise, and numbered from the journal counter
     * (JournalFactory::numbered()) unless $numbered is false. Written in a transaction of its own; the balance check
     * is deferred to a commit the test never reaches.
     *
     * @param  list<array{0: string, 1: int, 2: int, 3?: string}>  $lines
     * @param  array<string, mixed>  $attributes
     */
    public static function handWritten(FiscalPeriod $period, array $lines, array $attributes = [], bool $numbered = true): Journal
    {
        return DB::transaction(function () use ($period, $lines, $attributes, $numbered): Journal {
            $factory = Journal::factory()->forPeriod($period);
            $journal = ($numbered ? $factory->numbered() : $factory)->create([
                'total_amount' => Money::chhetrum(array_sum(array_column($lines, 1))),
                ...$attributes,
            ]);
            foreach ($lines as $index => $line) {
                JournalLine::factory()->create([
                    'journal_id' => $journal->id,
                    'line_no' => $index + 1,
                    'account_id' => LedgerChart::account($line[0])->id,
                    'debit_amount' => Money::chhetrum($line[1]),
                    'credit_amount' => Money::chhetrum($line[2]),
                    'party_kind' => isset($line[3]) ? PartyKind::Student : null,
                    'party_id' => $line[3] ?? null,
                ]);
            }

            return $journal;
        });
    }

    /** Posts $request in a transaction of its own, as an Action would. */
    public static function post(PostingRequest $request): JournalRef
    {
        return DB::transaction(fn (): JournalRef => app(Poster::class)->post($request));
    }

    /**
     * Nu. $ngultrum of cash received into cash on hand (1010, against 4290) on $date: the cash a test then pays out or
     * banks, which the cash guard refuses beyond what the box holds.
     */
    public static function cashReceived(int $ngultrum, string $date): JournalRef
    {
        return self::post(self::request([self::line('1010', Side::Debit, $ngultrum * 100), self::line('4290', Side::Credit, $ngultrum * 100)], $date, description: 'Cash received'));
    }

    /** Reverses $journal in a transaction of its own. */
    public static function reverse(JournalRef $journal, ?string $date = null, string $event = 'voided', string $reason = 'Entered twice'): JournalRef
    {
        return DB::transaction(fn (): JournalRef => app(Poster::class)->reverse($journal, $date === null ? null : CarbonImmutable::parse($date), $reason, $event));
    }
}
