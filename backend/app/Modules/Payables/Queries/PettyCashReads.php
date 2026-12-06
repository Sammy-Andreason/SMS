<?php

declare(strict_types=1);

namespace App\Modules\Payables\Queries;

use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Payables\Models\CashCount;
use App\Modules\Payables\Models\PettyCashVoucher;
use App\Modules\Payables\PettyCashRowKind;
use App\Modules\Payables\Posting\PettyCashSpent;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What a petty cash float holds and how it got there (design 3.9: "the running balance is the ledger balance of the
 * float account; nothing is stored"; plan E4, M7), for the petty cash screens (which may not reach the Ledger's
 * contracts themselves) and the petty cash book (E5).
 *
 * book() lists a float's vouchers over a range of days, each with the balance after it, anchored on the ledger: the
 * balance before the range and the float's movement on each day are the ledger's own, in one read
 * (AccountTotals::dailyMovements()). What moved the float on a day besides its vouchers and voids (a top-up, a journal,
 * the opening figures) is shown as one "other entries" row before the day's vouchers, so the balance at the end of every
 * day, and the last, is the ledger's.
 */
final readonly class PettyCashReads
{
    public function __construct(private AccountTotals $totals, private SourceJournals $journals) {}

    /** The ledger balance of $accountId as of the end of $asOf, or of everything posted. */
    public function balance(string $accountId, ?CarbonImmutable $asOf = null): Money
    {
        return $this->totals->balance($accountId, $asOf);
    }

    /**
     * The float $accountId from $from to $to, both included: its ledger balance before $from (`opening`) and at the end
     * of $to (`closing`), and the rows between, in order: a voucher (`voucher`, its amount out, on its entry date), a
     * void (`void`, the amount back, on its reversal's date), and the other entries (`other`) that moved the float on a
     * day, each with the change (signed) and the balance after it.
     *
     * @return array{opening: Money, closing: Money, rows: list<PettyCashBookRow>}
     */
    public function book(string $accountId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $first = $from->toDateString();
        $last = $to->toDateString();

        /** @var array<string, list<array{moment: int, kind: PettyCashRowKind, voucher: PettyCashVoucher, change: Money}>> $byDay */
        $byDay = [];
        foreach (PettyCashVoucher::query()->where('petty_cash_account_id', $accountId)->whereBetween('entry_date', [$first, $last])->get() as $voucher) {
            $byDay[$voucher->entry_date->toDateString()][] = ['moment' => $voucher->recorded_at->getTimestamp(), 'kind' => PettyCashRowKind::Voucher, 'voucher' => $voucher, 'change' => Money::zero()->minusAllowingNegative($voucher->amount)];
        }
        // A void lands on its reversal's day, the voucher's entry date or the day it was voided, never after the day it
        // was voided: a void whose reversal falls in the range was voided on or after $from (in the school's time zone,
        // so a day earlier in UTC is read too).
        $voided = PettyCashVoucher::query()->where('petty_cash_account_id', $accountId)->whereNotNull('voided_at')->where('voided_at', '>=', $from->subDay()->toDateString())->get()->keyBy('id');
        $ids = array_values(array_map(strval(...), $voided->keys()->all()));
        foreach ($ids === [] ? [] : $this->journals->journals(PettyCashSpent::SOURCE_TYPE, $ids, PettyCashSpent::VOID_EVENT) as $id => $journal) {
            $day = $journal->entryDate;
            $voucher = $voided->get($id);
            if ($voucher instanceof PettyCashVoucher && $voucher->voided_at !== null && $day->toDateString() >= $first && $day->toDateString() <= $last) {
                $byDay[$day->toDateString()][] = ['moment' => $voucher->voided_at->getTimestamp(), 'kind' => PettyCashRowKind::Void, 'voucher' => $voucher, 'change' => $voucher->amount];
            }
        }

        // The ledger's movement day by day, in one read: every day with a voucher or a void has lines on the float, and
        // what the day moved besides them is its other entries.
        $movements = $this->totals->dailyMovements($accountId, $from, $to);
        $days = array_unique([...array_keys($movements->days), ...array_keys($byDay)]);
        sort($days);
        $balance = $movements->before;
        $rows = [];
        foreach ($days as $day) {
            $date = CarbonImmutable::parse($day);
            $events = $byDay[$day] ?? [];
            // In the order they happened; a voucher before its own void at the same moment, then by number.
            usort($events, fn (array $a, array $b): int => [$a['moment'], $a['kind'] === PettyCashRowKind::Void, $a['voucher']->voucher_no] <=> [$b['moment'], $b['kind'] === PettyCashRowKind::Void, $b['voucher']->voucher_no]);
            $other = $movements->days[$day] ?? Money::zero();
            foreach ($events as $event) {
                $other = $other->minusAllowingNegative($event['change']);
            }
            if (! $other->isZero()) {
                $balance = $balance->plus($other);
                $rows[] = new PettyCashBookRow(PettyCashRowKind::Other, $date, null, $other, $balance);
            }
            foreach ($events as $event) {
                $balance = $balance->plus($event['change']);
                $rows[] = new PettyCashBookRow($event['kind'], $date, $event['voucher'], $event['change'], $balance);
            }
        }

        return ['opening' => $movements->before, 'closing' => $balance, 'rows' => $rows];
    }

    /** The latest count of $accountId: on the latest day counted, the latest entered. */
    public function lastCount(string $accountId): ?CashCount
    {
        return CashCount::query()->where('money_account_id', $accountId)->orderByDesc('counted_on')->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /** The count of $accountId that stands for $day: the latest entered that day, or null. */
    public function countOn(string $accountId, CarbonImmutable $day): ?CashCount
    {
        return CashCount::query()->where('money_account_id', $accountId)->where('counted_on', $day->toDateString())->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * The journal voucher $voucherId posted when it was recorded (P14), as its id and number, or null. A plain read.
     *
     * @return array{id: string, journal_no: string}|null
     */
    public function journal(string $voucherId): ?array
    {
        $ref = $this->journals->journal(PettyCashSpent::SOURCE_TYPE, $voucherId, PettyCashSpent::EVENT);

        return $ref === null ? null : ['id' => $ref->id, 'journal_no' => $ref->journalNo];
    }
}
