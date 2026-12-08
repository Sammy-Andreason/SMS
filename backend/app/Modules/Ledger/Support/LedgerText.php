<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\JournalKind;
use App\Platform\Money\Money;
use App\Platform\Ui\PartyLabels;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Lang;

/** How the ledger's screens and reports put a journal's facts into words. */
final class LedgerText
{
    /** A source type in words (`ledger.source_type.<type>`), or as it is stored when no words are kept for it. */
    public static function source(string $sourceType): string
    {
        $key = 'ledger.source_type.'.$sourceType;

        return Lang::has($key) ? (string) __($key) : $sourceType;
    }

    public static function kind(JournalKind $kind): string
    {
        return (string) __('ledger.journal_kind.'.$kind->value);
    }

    /** A running balance as the ledger shows it: one against the account's normal side (below zero) in brackets. */
    public static function balance(Money $balance): string
    {
        return $balance->chhetrum < 0 ? '('.Money::zero()->minusAllowingNegative($balance)->format().')' : $balance->format();
    }

    /** A month as the close, the pack and the reports name it: March 2026. */
    public static function month(CarbonInterface $day): string
    {
        return $day->translatedFormat('F Y');
    }

    /** A day as every list shows it: 3 Dec 2026. */
    public static function day(CarbonImmutable|string $day): string
    {
        return ($day instanceof CarbonImmutable ? $day : CarbonImmutable::parse($day))->format(Column::DATE_FORMAT);
    }

    /**
     * The names of the parties of a set of lines (each line's PartyRef, or null), by id: one PartyLabels call per kind
     * (a journal's page, a draft's).
     *
     * @param  iterable<PartyRef|null>  $parties
     * @return array<string, string>
     */
    public static function partyNames(iterable $parties): array
    {
        $byKind = [];
        foreach ($parties as $party) {
            if ($party !== null) {
                $byKind[$party->kind->value][] = $party->id;
            }
        }
        $names = [];
        foreach ($byKind as $kind => $ids) {
            $names += app(PartyLabels::class)->for($kind, $ids);
        }

        return $names;
    }
}
