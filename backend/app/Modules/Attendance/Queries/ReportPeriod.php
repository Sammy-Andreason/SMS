<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Queries;

use App\Modules\School\Models\AcademicYear;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The days an attendance report covers, from $from to $to (both included, dates only), and how it was asked for: a
 * day, a calendar month, an academic year or a range of at most MAX_RANGE_DAYS days. A month or a year is read from
 * the monthly summaries, a day or a range from the marks (AttendanceReports); both agree.
 */
final readonly class ReportPeriod
{
    public const string DAY = 'day';

    public const string MONTH = 'month';

    public const string YEAR = 'year';

    public const string RANGE = 'range';

    /** The longest range a report covers, in days, both ends included. */
    public const int MAX_RANGE_DAYS = 400;

    public CarbonImmutable $from;

    public CarbonImmutable $to;

    /** Both ends kept as dates alone (midnight UTC), whatever the time zone they came in. */
    private function __construct(public string $kind, CarbonImmutable $from, CarbonImmutable $to)
    {
        $this->from = self::day($from);
        $this->to = self::day($to);
    }

    /** $date's calendar day, at midnight UTC. */
    public static function day(CarbonImmutable $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date->toDateString(), 'UTC');
    }

    public static function fromDay(CarbonImmutable $date): self
    {
        return new self(self::DAY, $date, $date);
    }

    /** @param  string  $month  Y-m */
    public static function fromMonth(string $month): self
    {
        if (preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $month) !== 1) {
            throw new InvalidArgumentException("Not a month: [{$month}].");
        }

        $first = CarbonImmutable::createFromFormat('!Y-m-d', $month.'-01', 'UTC') ?: throw new InvalidArgumentException("Not a month: [{$month}].");

        return new self(self::MONTH, $first, $first->endOfMonth());
    }

    public static function fromAcademicYear(AcademicYear $year): self
    {
        return new self(self::YEAR, CarbonImmutable::parse($year->starts_on->toDateString()), CarbonImmutable::parse($year->ends_on->toDateString()));
    }

    /** From $from to $to, both included: at most MAX_RANGE_DAYS days, and $to not before $from. */
    public static function fromRange(CarbonImmutable $from, CarbonImmutable $to): self
    {
        [$from, $to] = [self::day($from), self::day($to)];
        if ($to->lessThan($from) || $from->diffInDays($to) + 1 > self::MAX_RANGE_DAYS) {
            throw new InvalidArgumentException('A range runs forwards over at most '.self::MAX_RANGE_DAYS.' days.');
        }

        return new self(self::RANGE, $from, $to);
    }

    /**
     * The period a report request asks for (the API's query, a screen's fields): `period` day (with `date`), month
     * (with `month`, Y-m), year (with `academic_year_id`) or range (with `from` and `to`). Left out, the period is
     * the month of $today, the date $today and the year the current one. Throws a ValidationException naming the
     * field at fault.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public static function parse(array $input, CarbonImmutable $today): self
    {
        $text = fn (string $key): ?string => is_string($input[$key] ?? null) && $input[$key] !== '' ? $input[$key] : null;
        $kind = $text('period') ?? self::MONTH;

        return match ($kind) {
            self::DAY => self::fromDay(self::date($text('date') ?? $today->toDateString(), 'date')),
            self::MONTH => self::month($text('month') ?? $today->format('Y-m')),
            self::YEAR => self::year($text('academic_year_id')),
            self::RANGE => self::range(self::date($text('from') ?? '', 'from'), self::date($text('to') ?? '', 'to')),
            default => throw ValidationException::withMessages(['period' => __('attendance.reports.invalid_period')]),
        };
    }

    /** Whether the report reads the monthly summaries (a month or a year) rather than the marks. */
    public function readsSummaries(): bool
    {
        return $this->kind === self::MONTH || $this->kind === self::YEAR;
    }

    /** @return array{kind: string, from: string, to: string} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'from' => $this->from->toDateString(), 'to' => $this->to->toDateString()];
    }

    private static function date(string $value, string $field): CarbonImmutable
    {
        $date = preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC') : null;

        return $date instanceof CarbonImmutable && $date->toDateString() === $value
            ? $date
            : throw ValidationException::withMessages([$field => __('attendance.reports.invalid_date')]);
    }

    private static function month(string $value): self
    {
        try {
            return self::fromMonth($value);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['month' => __('attendance.reports.invalid_month')]);
        }
    }

    private static function year(?string $id): self
    {
        // A year asked for must be one of the school's (scoped query); none asked for is the current (else latest) one.
        $year = $id === null ? AcademicYear::resolve(null) : (Str::isUuid($id) ? AcademicYear::query()->whereKey($id)->first() : null);

        return $year !== null ? self::fromAcademicYear($year) : throw ValidationException::withMessages(['academic_year_id' => __('attendance.reports.invalid_year')]);
    }

    private static function range(CarbonImmutable $from, CarbonImmutable $to): self
    {
        try {
            return self::fromRange($from, $to);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['to' => __('attendance.reports.invalid_range', ['days' => self::MAX_RANGE_DAYS])]);
        }
    }
}
