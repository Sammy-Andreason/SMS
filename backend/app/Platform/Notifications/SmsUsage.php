<?php

declare(strict_types=1);

namespace App\Platform\Notifications;

use App\Platform\Database\Rows;
use App\Platform\Money\Money;
use App\Platform\Notifications\Contracts\ActiveStudentCount;
use App\Platform\Settings\RequestMemo;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The current school's SMS meter (sms_usage_monthly, by the school's local month) and its cap (D31, ruling R3).
 *
 * The cap counts messages (D31: 3 per active student), and the meter keeps both the messages (`count`) and the
 * segments they took (`segments`, the unit a gateway bills: a long or non-Latin text is several), with their cost.
 * Segments are for cost only; they never stop a send. What counts: every SMS the Notifier queued, sent or failed
 * (a gateway may charge for a failed attempt); never a skipped one, and never a login code (Identity sends those
 * itself). record() and rebuild() share that rule (record() is the only meter write), so a rebuild equals the meter
 * kept send by send. The cap is remembered per school for the request or job (scoped); the count never is.
 */
final class SmsUsage implements RequestMemo
{
    /** A month with nothing metered. */
    private const array NONE = ['count' => 0, 'segments' => 0, 'cost' => 0];

    /** @var array<string, int> school id => cap */
    private array $caps = [];

    public function __construct(
        private readonly CurrentSchool $current,
        private readonly SchoolClock $clock,
        private readonly ActiveStudentCount $students,
    ) {}

    /**
     * Meters one send in one statement. The upsert locks the month's row until the transaction ends, so the cap
     * check and the count it allows are one step: a second send waits for the first to commit, then checks against
     * its count (two sends at once cannot both take the last place).
     *
     * @internal public for the concurrency test, whose second process runs this very statement
     */
    public const string METER = <<<'SQL'
        insert into sms_usage_monthly as u (id, school_id, month, count, segments, cost_amount, created_at, updated_at)
        values (?, ?, ?, 1, ?, ?, now(), now())
        on conflict (school_id, month) do update
            set count = u.count + 1, segments = u.segments + excluded.segments, cost_amount = u.cost_amount + excluded.cost_amount,
                updated_at = now()
            where cast(? as integer) is null or u.count + 1 <= cast(? as integer)
        returning id
        SQL;

    /**
     * Meters one message of $segments segments costing $cost to the month of $at (default now), in the send
     * transaction. With $cap (messages), only if the month's messages stay within it: false (nothing added) when
     * they would not.
     */
    public function record(int $segments, Money $cost, ?DateTimeInterface $at = null, ?int $cap = null): bool
    {
        if ($cap !== null && $cap < 1) {
            return false;
        }

        $metered = DB::select(self::METER, [
            (string) Str::uuid7(), $this->current->require()->id, $this->monthOf($at)->toDateString(), $segments, $cost->chhetrum, $cap, $cap,
        ]);

        return $metered !== [];
    }

    /** The messages metered so far in the school's current month (what the cap counts). */
    public function sentThisMonth(): int
    {
        return $this->read($this->clock->now())['count'] ?? 0;
    }

    /**
     * The school's monthly cap: the owner's number on the schools row, else the default rate x its active students,
     * worked out now (never stored, so it follows the roll). No active students and no number: 0.
     */
    public function cap(): int
    {
        $school = $this->current->require();

        return $this->caps[$school->id] ??= $school->sms_monthly_cap ?? self::defaultCap($this->students->current());
    }

    /** The cap of a school the owner has set no number for, with $students active students (D31, ruling R3). */
    public static function defaultCap(int $students): int
    {
        return self::rate() * $students;
    }

    /** The default cap per active student (D31). */
    public static function rate(): int
    {
        $rate = config('sms.default_cap_per_active_student');

        return is_int($rate) ? $rate : throw new LogicException('sms.default_cap_per_active_student must be an integer.');
    }

    /**
     * Works the month holding $at (any instant in the school's local month) out again from the deliveries and writes
     * it. Returns what the meter held, read under the row's lock, beside what it holds now, so a send that commits
     * meanwhile is neither lost (it waits for the lock, then adds to the rebuilt count) nor taken for drift. A month
     * with no row and no deliveries is left without one.
     *
     * @return array{stored: array{count: int, segments: int, cost: int}, rebuilt: array{count: int, segments: int, cost: int}}
     */
    public function rebuild(DateTimeInterface $at): array
    {
        $month = $this->monthOf($at);

        return DB::transaction(function () use ($month): array {
            $stored = $this->read($month, lock: true);
            $rebuilt = $this->fromDeliveries($month);

            if ($stored === null) {
                if ($rebuilt === self::NONE) {
                    return ['stored' => $rebuilt, 'rebuilt' => $rebuilt];
                }

                // A first send may be creating the row right now: create it (or wait for that one), lock it, count again.
                $this->insertEmpty($month);
                $stored = $this->read($month, lock: true) ?? self::NONE;
                $rebuilt = $this->fromDeliveries($month);
            }

            DB::update(
                'update sms_usage_monthly set count = ?, segments = ?, cost_amount = ?, updated_at = now() where month = ?',
                [$rebuilt['count'], $rebuilt['segments'], $rebuilt['cost'], $month->toDateString()],
            );

            return ['stored' => $stored, 'rebuilt' => $rebuilt];
        });
    }

    /**
     * The meter's messages (count), segments and cost for the month holding $at (any instant in the school's local
     * month), or null when the month has no row. $lock holds the row until the transaction ends.
     *
     * @return array{count: int, segments: int, cost: int}|null
     */
    public function read(DateTimeInterface $at, bool $lock = false): ?array
    {
        $row = DB::selectOne(
            'select count, segments, cost_amount as cost from sms_usage_monthly where month = ?'.($lock ? ' for update' : ''),
            [$this->monthOf($at)->toDateString()],
        );

        return $row === null ? null : self::usage($row);
    }

    /** @return array{count: int, segments: int, cost: int} what the month's deliveries add up to (record()'s rule) */
    private function fromDeliveries(CarbonImmutable $month): array
    {
        $row = DB::selectOne(
            'select count(*) as count, coalesce(sum(segments), 0) as segments, coalesce(sum(cost_amount), 0) as cost
               from notification_deliveries
              where channel = ? and status <> ? and created_at >= ? and created_at < ?',
            [Channel::Sms->value, DeliveryStatus::SkippedCap->value, $month->setTimezone('UTC'), $month->addMonth()->setTimezone('UTC')],
        );

        return self::usage($row);
    }

    /** @return array{count: int, segments: int, cost: int} */
    private static function usage(mixed $row): array
    {
        return ['count' => Rows::int($row, 'count'), 'segments' => Rows::int($row, 'segments'), 'cost' => Rows::int($row, 'cost')];
    }

    private function insertEmpty(CarbonImmutable $month): void
    {
        DB::statement(
            'insert into sms_usage_monthly (id, school_id, month, count, segments, cost_amount, created_at, updated_at)
             values (?, ?, ?, 0, 0, 0, now(), now()) on conflict (school_id, month) do nothing',
            [(string) Str::uuid7(), $this->current->require()->id, $month->toDateString()],
        );
    }

    /** Midnight on the first of the school's month holding $at (default now), in the school's time zone. */
    public function monthOf(?DateTimeInterface $at): CarbonImmutable
    {
        return $this->clock->local($at ?? $this->clock->now())->startOfMonth();
    }

    public function forget(): void
    {
        $this->caps = [];
    }
}
