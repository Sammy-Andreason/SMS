<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Support\ReceiptNumbers;
use App\Modules\Ledger\Contracts\Periods;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Numbering\NumberFormat;
use App\Platform\Numbering\Numbering;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use Throwable;

/**
 * The receipt register of a financial year (design 8.1, C14 carry 6): every number the receipt counter handed out in
 * that year (D28: gapless per financial year, Numbering), in order, each with its receipt, voided ones included. A
 * receipt's year is the financial year its entry date lies in (Periods), the scope RecordPayment numbered it in.
 *
 * A receipt's place is read from its number with every pattern the school's receipt setting has held (review I1,
 * ruling: the current one, then each earlier one the setting's audited changes name, then the default; the first that
 * reads it wins), so a pattern changed mid-year keeps the old receipts in their places. Two receipts read as one
 * number are flagged (review M6). Any receipt still unread makes the year not provable: no number is then called
 * missing, and the register says how many it cannot read.
 */
final class ReceiptRegister
{
    /**
     * The financial years receipts were numbered in, with the current one, in order.
     *
     * @return list<string>
     */
    public static function years(): array
    {
        $years = app(Numbering::class)->scopes(ReceiptNumbers::COUNTER);
        $current = self::currentYear();
        if ($current !== null && ! in_array($current, $years, true)) {
            $years[] = $current;
            sort($years);
        }

        return $years;
    }

    /** The financial year today is in, if the books have it (fiscalYearName refuses a day in none). */
    public static function currentYear(): ?string
    {
        try {
            return app(Periods::class)->fiscalYearName(app(SchoolClock::class)->today());
        } catch (Throwable) {
            return null;
        }
    }

    /** $name read once for the register, or null when the books have no year by that name. */
    public static function year(string $name): ?RegisterYear
    {
        $range = app(Periods::class)->fiscalYearRange($name);
        if ($range === null) {
            return null;
        }

        $patterns = [];
        foreach (self::patterns() as $pattern) {
            try {
                $patterns[] = NumberFormat::sequencePattern($pattern, ['FY' => $name]);
            } catch (InvalidArgumentException) {
                // A pattern that named a token no longer given numbered nothing here.
            }
        }

        return new RegisterYear($name, $range[0], $range[1], app(Numbering::class)->issued(ReceiptNumbers::COUNTER, $name), array_values(array_unique($patterns)));
    }

    /**
     * Every pattern the receipt setting has held: the current one, then each earlier one from the setting's audited
     * changes (newest first), then the default.
     *
     * @return list<string>
     */
    public static function patterns(): array
    {
        $settings = app(Settings::class);
        $patterns = [$settings->string(ReceiptNumbers::FORMAT)];
        $row = SchoolSetting::query()->where('key', ReceiptNumbers::FORMAT)->first(['id']);
        if ($row !== null) {
            $changes = AuditEvent::query()->where('subject_type', $row->getMorphClass())->where('subject_id', $row->id)
                ->orderByDesc('occurred_at')->orderByDesc('id')->get(['id', 'before', 'after']);
            foreach ($changes as $change) {
                foreach ([$change->after, $change->before] as $values) {
                    $patterns[] = self::text($values['value'] ?? null);
                }
            }
        }
        $patterns[] = self::text($settings->definition(ReceiptNumbers::FORMAT)->defaultFor(app(CurrentSchool::class)->require()));

        return array_values(array_unique(array_filter($patterns, fn (?string $pattern): bool => $pattern !== null && $pattern !== '')));
    }

    /**
     * The counts that prove the year whole, in one statement: issued (by the counter), listed (the year's receipts),
     * read (numbers 1 to issued with a receipt), duplicated (numbers read on more than one receipt), unread (receipts no
     * pattern reads, or read past the counter); missing is null when any is unread (not provable).
     *
     * @return array{issued: int, listed: int, missing: int|null, duplicated: int, unread: int}
     */
    public static function counts(RegisterYear $year): array
    {
        $row = DB::query()->fromSub(self::payments($year), 'p')
            ->selectRaw('count(*)::int as listed, count(*) filter (where p.seq is null or p.seq < 1 or p.seq > ?)::int as unread, count(distinct p.seq) filter (where p.seq between 1 and ?)::int as read, (count(p.seq) filter (where p.seq between 1 and ?) - count(distinct p.seq) filter (where p.seq between 1 and ?))::int as duplicated', [$year->issued, $year->issued, $year->issued, $year->issued])
            ->first();
        $count = fn (string $column): int => is_object($row) && is_int($row->{$column} ?? null) ? $row->{$column} : 0;
        $unread = $count('unread');

        return ['issued' => $year->issued, 'listed' => $count('listed'), 'missing' => $unread > 0 ? null : $year->issued - $count('read'), 'duplicated' => $count('duplicated'), 'unread' => $unread];
    }

    /**
     * Every number 1 to issued in order, each with its receipt (`copies` > 1 when several read as it) or none
     * (missing); with $withMissing false, only the numbers with a receipt (a year not provable). Read lazily, a page at
     * a time.
     *
     * @return LazyCollection<int, object{sequence: int, receipt_no: string|null, entry_date: string|null, method: string|null, amount: int|null, voided: bool|null, students: string|null, copies: int}>
     */
    public static function numbers(RegisterYear $year, bool $withMissing = true): LazyCollection
    {
        $query = DB::query()->fromRaw('generate_series(1, ?::int) as s(n)', [$year->issued]);
        $payments = DB::query()->fromSub(self::payments($year), 'q')->selectRaw('q.*, count(*) over (partition by q.seq)::int as copies');
        $withMissing ? $query->leftJoinSub($payments, 'p', 'p.seq', '=', 's.n') : $query->joinSub($payments, 'p', 'p.seq', '=', 's.n');

        /** @var LazyCollection<int, object{sequence: int, receipt_no: string|null, entry_date: string|null, method: string|null, amount: int|null, voided: bool|null, students: string|null, copies: int}> */
        return $query->selectRaw('s.n::int as sequence, p.receipt_no, p.entry_date, p.method, p.amount, p.voided, p.students, coalesce(p.copies, 0)::int as copies')
            ->orderBy('s.n')->orderBy('p.receipt_no')
            ->lazy(500);
    }

    /**
     * The year's receipts no pattern places among the numbers issued, by receipt number.
     *
     * @return LazyCollection<int, object{receipt_no: string, entry_date: string, method: string, amount: int, voided: bool, students: string|null}>
     */
    public static function unread(RegisterYear $year): LazyCollection
    {
        /** @var LazyCollection<int, object{receipt_no: string, entry_date: string, method: string, amount: int, voided: bool, students: string|null}> */
        return DB::query()->fromSub(self::payments($year), 'p')->whereRaw('(p.seq is null or p.seq < 1 or p.seq > ?)', [$year->issued])
            ->selectRaw('p.receipt_no, p.entry_date, p.method, p.amount, p.voided, p.students')
            ->orderBy('p.receipt_no')->lazy(500);
    }

    /** The year's receipts (entered in its days), each with its place read by the first pattern that reads it (`seq`). */
    private static function payments(RegisterYear $year): QueryBuilder
    {
        $seq = $year->patterns === [] ? 'null::bigint' : 'coalesce('.implode(', ', array_fill(0, count($year->patterns), '(substring(fee_payments.receipt_no from ?))::bigint')).')';

        return FeeCollections::received()->toBase()
            ->whereBetween('fee_payments.entry_date', [$year->from->toDateString(), $year->to->toDateString()])
            ->selectRaw('fee_payments.receipt_no, fee_payments.entry_date::text as entry_date, fee_payments.method, fee_payments.amount, fee_payments.voided_at is not null as voided, '.FeeCollections::STUDENTS.' as students')
            ->selectRaw("{$seq} as seq", $year->patterns);
    }

    /** A setting's value as audited: the text, or its JSON-encoded form decoded. */
    private static function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $decoded = json_decode($value, true);

        return is_string($decoded) ? $decoded : $value;
    }
}
