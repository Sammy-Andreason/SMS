<?php

declare(strict_types=1);

namespace App\Modules\Payables\Queries;

use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Payables\Models\CashCount;
use App\Modules\Payables\Models\PettyCashVoucher;
use App\Modules\Payables\Posting\PettyCashSpent;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What a petty cash float holds and how it got there (design 3.9: "the running balance is the ledger balance of the
 * float account; nothing is stored"; plan E4, M7), for the petty cash screens (which may not reach the Ledger's
 * contracts themselves) and the petty cash book (E5).
 *
 * book() lists a float's vouchers over a range of days, each with the balance after it, anchored on the ledger: the
 * balance at the start, and at the end of every day with a voucher or a void, are the ledger's own (AccountTotals). What
 * moved the float besides vouchers (a top-up, a journal, the opening figures) is shown as one "other entries" row
 * before the day's vouchers, worked out as the difference, so the last balance is always the ledger's.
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
     * void (`void`, the amount back, on its reversal's date), and the other entries (`other`) that moved the float up to
     * and including a day, each with the change (signed) and the balance after it.
     *
     * @return array{opening: Money, closing: Money, rows: list<array{kind: string, date: CarbonImmutable, voucher: PettyCashVoucher|null, change: Money, balance: Money}>}
     */
    public function book(string $accountId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $first = $from->toDateString();
        $last = $to->toDateString();

        // Each event: [day, moment, order, kind, voucher, change].
        $events = [];
        foreach (PettyCashVoucher::query()->where('petty_cash_account_id', $accountId)->whereBetween('entry_date', [$first, $last])->get() as $voucher) {
            $events[] = [$voucher->entry_date->toDateString(), $voucher->recorded_at->getTimestamp(), 0, 'voucher', $voucher, Money::zero()->minusAllowingNegative($voucher->amount)];
        }
        // A void lands on its reversal's day, which is never before the voucher was voided (in the school's time zone,
        // so a day earlier in UTC is read too).
        $voided = PettyCashVoucher::query()->where('petty_cash_account_id', $accountId)->whereNotNull('voided_at')->where('voided_at', '>=', $from->subDay()->toDateString())->get()->keyBy('id');
        $ids = array_values(array_map(strval(...), $voided->keys()->all()));
        foreach ($ids === [] ? [] : $this->journals->entryDates(PettyCashSpent::SOURCE_TYPE, $ids, PettyCashSpent::VOID_EVENT) as $id => $day) {
            $voucher = $voided->get($id);
            if ($voucher instanceof PettyCashVoucher && $voucher->voided_at !== null && $day->toDateString() >= $first && $day->toDateString() <= $last) {
                $events[] = [$day->toDateString(), $voucher->voided_at->getTimestamp(), 1, 'void', $voucher, $voucher->amount];
            }
        }
        usort($events, fn (array $a, array $b): int => [$a[0], $a[1], $a[2], $a[4]->voucher_no] <=> [$b[0], $b[1], $b[2], $b[4]->voucher_no]);

        $opening = $this->totals->balance($accountId, $from->subDay());
        $rows = [];
        $balance = $opening;
        $byDay = [];
        foreach ($events as $event) {
            $byDay[$event[0]][] = $event;
        }
        foreach ($byDay as $day => $dayEvents) {
            $date = CarbonImmutable::parse($day);
            $end = $this->totals->balance($accountId, $date);
            $start = $end;
            foreach ($dayEvents as $event) {
                $start = $start->minusAllowingNegative($event[5]);
            }
            $balance = $this->other($rows, $date, $balance, $start);
            foreach ($dayEvents as $event) {
                $balance = $balance->plus($event[5]);
                $rows[] = ['kind' => $event[3], 'date' => $date, 'voucher' => $event[4], 'change' => $event[5], 'balance' => $balance];
            }
        }
        $closing = $this->totals->balance($accountId, $to);
        $this->other($rows, $to, $balance, $closing);

        return ['opening' => $opening, 'closing' => $closing, 'rows' => $rows];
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

    /**
     * Adds an "other entries" row on $date to $rows when the float moved from $from to $to by anything but its vouchers;
     * the balance after it.
     *
     * @param  list<array{kind: string, date: CarbonImmutable, voucher: PettyCashVoucher|null, change: Money, balance: Money}>  $rows
     */
    private function other(array &$rows, CarbonImmutable $date, Money $from, Money $to): Money
    {
        $change = $to->minusAllowingNegative($from);
        if (! $change->isZero()) {
            $rows[] = ['kind' => 'other', 'date' => $date, 'voucher' => null, 'change' => $change, 'balance' => $to];
        }

        return $to;
    }
}
