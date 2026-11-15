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

    /** Posts $request in a transaction of its own, as an Action would. */
    public static function post(PostingRequest $request): JournalRef
    {
        return DB::transaction(fn (): JournalRef => app(Poster::class)->post($request));
    }

    /** Reverses $journal in a transaction of its own. */
    public static function reverse(JournalRef $journal, ?string $date = null, string $event = 'voided', string $reason = 'Entered twice'): JournalRef
    {
        return DB::transaction(fn (): JournalRef => app(Poster::class)->reverse($journal, $date === null ? null : CarbonImmutable::parse($date), $reason, $event));
    }
}
