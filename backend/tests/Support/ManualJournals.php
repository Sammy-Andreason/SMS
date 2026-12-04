<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Ledger\Actions\SaveJournalDraft;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Models\JournalDraft;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/** Manual journal drafts for the ledger tests (L3), saved by whoever is signed in in the current school. */
final class ManualJournals
{
    /**
     * One line of a draft, on the account with $code.
     *
     * @return array{account_id: string, side: Side, amount: Money, party: ?PartyRef, memo: ?string}
     */
    public static function line(string $code, Side $side, int $chhetrum, ?PartyRef $party = null, ?string $memo = null): array
    {
        return ['account_id' => LedgerChart::account($code)->id, 'side' => $side, 'amount' => Money::chhetrum($chhetrum), 'party' => $party, 'memo' => $memo];
    }

    /**
     * A draft with $lines (new, or $draft saved again).
     *
     * @param  list<array{account_id: string, side: Side, amount: Money, party: ?PartyRef, memo: ?string}>  $lines
     */
    public static function draft(array $lines, string $date = '2027-01-20', ?string $override = null, ?JournalDraft $draft = null, string $description = 'Depreciation for January'): JournalDraft
    {
        return app(SaveJournalDraft::class)->handle($draft, CarbonImmutable::parse($date), $description, $lines, $override);
    }

    /** A balanced draft: Nu. $ngultrum of stationery (5120, a note on it) paid from the bank (1100). */
    public static function stationery(string $date = '2027-01-20', int $ngultrum = 1_000, string $description = 'Depreciation for January'): JournalDraft
    {
        return self::draft([self::line('5120', Side::Debit, $ngultrum * 100, memo: 'Printer paper'), self::line('1100', Side::Credit, $ngultrum * 100)], $date, description: $description);
    }
}
