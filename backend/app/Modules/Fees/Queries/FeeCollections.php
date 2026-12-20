<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\DepositKind;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * The money collected (design 8.1, C14): the payments recorded, read by the day their journal is dated (the payment's
 * `entry_date`: P6, so a payment backdated or posted on today's date for a closed month is where the books put it),
 * and the voids, by the day their reversal is dated (SourceJournals::journals: the original's day while its month
 * was open, else the day voided; carry 2). A payment counts gross on the day recorded, voided or not: its P6 debit
 * stays in the books and its reversal is a credit, so the deposit accounts' debits are what was recorded.
 *
 * By head or class a payment is split as P6 split it when it was recorded: what was allocated at receipt to each
 * charge (its head, its enrolment's class), and the rest of each line in advance. Later allocations (P8) and releases
 * (P9) move money between receivable and advance, not into the bank, so they are not collections. A void is split the
 * same way. Opening credits (C15) are not collections: they come from no deposit account.
 */
final class FeeCollections
{
    /** Each payment's students' names, as SQL over `fee_payments` (the day sheet and the register; simplify #3). */
    public const string STUDENTS = "(select string_agg(s.first_name || ' ' || s.last_name, ', ' order by l.id) from fee_payment_lines l join students s on s.id = l.student_id where l.fee_payment_id = fee_payments.id)";

    /** The groupings of collections by period. */
    public const array BY = ['day', 'month', 'head', 'class', 'method'];

    /**
     * The payments recorded on $day, in the order recorded, each with its students' names: the day sheet's receipts.
     * Read lazily, a page at a time.
     *
     * @return LazyCollection<int, object{id: string, receipt_no: string, method: string, deposit_account_id: string|null, amount: int, voided: bool, students: string}>
     */
    public static function receiptsOn(CarbonImmutable $day): LazyCollection
    {
        /** @var LazyCollection<int, object{id: string, receipt_no: string, method: string, deposit_account_id: string|null, amount: int, voided: bool, students: string}> */
        return self::received()->where('fee_payments.entry_date', $day->toDateString())->toBase()
            ->selectRaw('fee_payments.id::text as id, fee_payments.receipt_no, fee_payments.method, fee_payments.deposit_account_id::text as deposit_account_id, fee_payments.amount, fee_payments.voided_at is not null as voided, '.self::STUDENTS.' as students')
            ->orderBy('fee_payments.recorded_at')->orderBy('fee_payments.id')
            ->lazy(200);
    }

    /**
     * The security deposits received on $day (their journal's day), in the order recorded, voided or not, each with
     * its student: the day sheet's own block for them (the pilot accountant's answer 14). Never an opening deposit,
     * which is no money received.
     *
     * @return Collection<int, FeeDeposit>
     */
    public static function depositsOn(CarbonImmutable $day): Collection
    {
        return FeeDeposit::query()->where('kind', DepositKind::Received)->where('entry_date', $day->toDateString())
            ->with('student')->orderBy('recorded_at')->orderBy('id')->get();
    }

    /**
     * What was recorded from $from to $to, by method and by deposit account: key => [amount, voided] (voided: of
     * those payments, the ones since voided).
     *
     * @return array{method: array<string, array{amount: Money, voided: Money, receipts: int}>, account: array<string, array{amount: Money, voided: Money, receipts: int}>}
     */
    public static function recordedBy(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $totals = ['method' => [], 'account' => []];
        foreach (['method' => 'fee_payments.method', 'account' => "coalesce(fee_payments.deposit_account_id::text, '')"] as $kind => $column) {
            $rows = self::received()->whereBetween('fee_payments.entry_date', [$from->toDateString(), $to->toDateString()])->toBase()
                ->selectRaw("{$column} as k, sum(fee_payments.amount)::bigint as amount, sum(case when fee_payments.voided_at is not null then fee_payments.amount else 0 end)::bigint as voided, count(*)::int as receipts")
                ->groupByRaw($column)->orderByRaw($column)->get();
            foreach ($rows as $row) {
                /** @var object{k: string, amount: int|string, voided: int|string, receipts: int} $row */
                $totals[$kind][$row->k] = ['amount' => Money::chhetrum((int) $row->amount), 'voided' => Money::chhetrum((int) $row->voided), 'receipts' => $row->receipts];
            }
        }

        return $totals;
    }

    /**
     * The deposit accounts the payments recorded from $from to $to went into (simplify #8).
     *
     * @return list<string>
     */
    public static function depositAccountIds(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_values(array_filter(self::received()->whereBetween('fee_payments.entry_date', [$from->toDateString(), $to->toDateString()])
            ->whereNotNull('fee_payments.deposit_account_id')->distinct()->orderBy('fee_payments.deposit_account_id')
            ->toBase()->pluck('fee_payments.deposit_account_id')->all(), is_string(...)));
    }

    /**
     * Collections from $from to $to grouped $by (BY): key => label, receipts recorded, recorded, voided (by the void's
     * day in the books), in the grouping's order. What was recorded is summed in SQL, by day, method and head or class
     * (a few rows a day, however many payments); the voids of the range, few, are read by payment for their days.
     *
     * @return array<string, array{label: string, receipts: int, recorded: Money, voided: Money}>
     */
    public static function grouped(CarbonImmutable $from, CarbonImmutable $to, string $by): array
    {
        /** @var array<string, array{label: string, order: string, receipts: int, recorded: Money, voided: Money}> $groups */
        $groups = [];
        $add = function (object $row, CarbonImmutable $on, bool $voided) use (&$groups, $by): void {
            /** @var object{entry_date: string, method: string, k: string|null, label: string|null, position: int|null, receipts: int, amount: int|string} $row */
            [$key, $label, $order] = self::groupOf($row, $by, $on);
            $groups[$key] ??= ['label' => $label, 'order' => $order, 'receipts' => 0, 'recorded' => Money::zero(), 'voided' => Money::zero()];
            $amount = Money::chhetrum((int) $row->amount);
            if ($voided) {
                $groups[$key]['voided'] = $groups[$key]['voided']->plus($amount);
            } else {
                $groups[$key]['recorded'] = $groups[$key]['recorded']->plus($amount);
                $groups[$key]['receipts'] += $row->receipts;
            }
        };

        $recorded = self::received()->whereBetween('fee_payments.entry_date', [$from->toDateString(), $to->toDateString()]);
        foreach (self::summed(self::pieces($recorded, $by), byPayment: false) as $row) {
            $add($row, CarbonImmutable::parse($row->entry_date), false);
        }

        $voids = self::voidDays($from, $to);
        if ($voids !== []) {
            foreach (self::summed(self::pieces(self::received()->whereIn('fee_payments.id', array_keys($voids)), $by), byPayment: true) as $row) {
                $add($row, $voids[(string) $row->payment_id], true);
            }
        }

        uasort($groups, fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return array_map(fn (array $group): array => ['label' => $group['label'], 'receipts' => $group['receipts'], 'recorded' => $group['recorded'], 'voided' => $group['voided']], $groups);
    }

    /**
     * $pieces summed by the entry day (or, $byPayment, by the payment: a void is dated its own way), method and head or
     * class: one row each, with how many payments it holds.
     *
     * @return iterable<object{payment_id: string|null, entry_date: string, method: string, k: string|null, label: string|null, position: int|null, receipts: int, amount: int|string}>
     */
    private static function summed(QueryBuilder $pieces, bool $byPayment): iterable
    {
        $first = $byPayment ? 'x.payment_id' : 'x.entry_date';

        /** @var iterable<object{payment_id: string|null, entry_date: string, method: string, k: string|null, label: string|null, position: int|null, receipts: int, amount: int|string}> */
        return DB::query()->fromSub($pieces, 'x')
            ->groupByRaw("{$first}, x.method, x.k, x.label, x.position")
            ->selectRaw(($byPayment ? 'x.payment_id' : 'null as payment_id').', min(x.entry_date) as entry_date, x.method, x.k, x.label, x.position, count(distinct x.payment_id)::int as receipts, sum(x.amount)::bigint as amount')
            ->get();
    }

    /**
     * The voided payments whose reversal the books date from $from to $to, by payment id: the day of the reversal.
     *
     * @return array<string, CarbonImmutable>
     */
    public static function voidDays(CarbonImmutable $from, CarbonImmutable $to): array
    {
        // A reversal is dated the payment's entry date or the day voided, both on or after the entry date: so a
        // payment entered after $to, or voided (in UTC, a day's slack for the school's zone) before $from, has none
        // in the range.
        $candidates = self::received()->whereNotNull('fee_payments.voided_at')
            ->where('fee_payments.entry_date', '<=', $to->toDateString())
            ->where('fee_payments.voided_at', '>=', $from->subDay()->toDateString())
            ->get(['fee_payments.id', 'fee_payments.voided_at']);
        if ($candidates->isEmpty()) {
            return [];
        }

        $clock = app(SchoolClock::class);
        $voidedAt = [];
        foreach ($candidates as $payment) {
            $voidedAt[$payment->id] = $payment->voided_at ?? $clock->now();
        }
        $days = [];
        foreach (ReversalDays::of(PaymentRecorded::SOURCE_TYPE, $voidedAt) as $id => $day) {
            if (! $day->lessThan($from) && ! $day->greaterThan($to)) {
                $days[$id] = $day;
            }
        }

        return $days;
    }

    /**
     * The payments received into a money account: every one but those that are no money received (an opening credit,
     * a payment from the security deposit: PaymentMethod::notReceived()).
     *
     * @return Builder<FeePayment>
     */
    public static function received(): Builder
    {
        return FeePayment::query()->whereNotIn('fee_payments.method', array_map(fn (PaymentMethod $method): string => $method->value, PaymentMethod::notReceived()));
    }

    /**
     * Each payment $payments selects as the pieces grouping $by needs: the whole payment (day, month, method), or what
     * it allocated at receipt to each head or class and each line's rest in advance (head, class).
     *
     * @param  Builder<FeePayment>  $payments
     */
    private static function pieces(Builder $payments, string $by): QueryBuilder
    {
        $ids = (clone $payments)->select('fee_payments.id');
        if (! in_array($by, ['head', 'class'], true)) {
            return $payments->toBase()->selectRaw('fee_payments.id::text as payment_id, fee_payments.entry_date::text as entry_date, fee_payments.method, null::text as k, null::text as label, null::int as position, fee_payments.amount');
        }

        $atReceipt = 'a.at_receipt and a.releases_allocation_id is null';
        $allocated = DB::table('fee_payments as p')->join('fee_payment_lines as l', 'l.fee_payment_id', '=', 'p.id')
            ->join('fee_allocations as a', fn (JoinClause $join) => $join->on('a.fee_payment_line_id', '=', 'l.id')->whereRaw($atReceipt))
            ->join('fee_charges as c', 'c.id', '=', 'a.fee_charge_id');
        if ($by === 'head') {
            $allocated->join('fee_heads as g', 'g.id', '=', 'c.fee_head_id');
        } else {
            $allocated->join('enrolments as e', 'e.id', '=', 'c.enrolment_id')->join('classes as g', 'g.id', '=', 'e.class_id');
        }
        $allocated->whereIn('p.id', $ids)
            ->selectRaw('p.id::text as payment_id, p.entry_date::text as entry_date, p.method, g.id::text as k, g.name as label, g.position, a.amount');

        $advance = DB::table('fee_payments as p')->join('fee_payment_lines as l', 'l.fee_payment_id', '=', 'p.id')->whereIn('p.id', $ids)
            ->selectRaw("p.id::text as payment_id, p.entry_date::text as entry_date, p.method, null as k, null as label, null as position, (l.amount - coalesce((select sum(a.amount) from fee_allocations a where a.fee_payment_line_id = l.id and {$atReceipt}), 0))::bigint as amount");

        return DB::query()->fromSub($allocated->unionAll($advance), 'x')->where('x.amount', '<>', 0);
    }

    /**
     * The group a piece falls in $by, dated $on (its entry date, or its void's day): key, label, sort order.
     *
     * @param  object{entry_date: string, method: string, k: string|null, label: string|null, position: int|null}  $piece
     * @return array{string, string, string}
     */
    private static function groupOf(object $piece, string $by, CarbonImmutable $on): array
    {
        return match ($by) {
            'month' => [$on->format('Y-m'), $on->format('F Y'), $on->format('Y-m')],
            'method' => [$piece->method, (string) __('fees.payment.method.'.$piece->method), sprintf('%02d', (int) array_search(PaymentMethod::tryFrom($piece->method), PaymentMethod::cases(), true))],
            'head', 'class' => $piece->k === null
                ? ['', (string) __('fees.reports.in_advance'), '~']
                : [$piece->k, (string) $piece->label, sprintf('%06d', (int) $piece->position).$piece->label],
            default => [$on->toDateString(), $on->format('j M Y'), $on->toDateString()],
        };
    }
}
