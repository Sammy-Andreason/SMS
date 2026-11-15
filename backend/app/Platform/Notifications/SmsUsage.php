<?php

declare(strict_types=1);

namespace App\Platform\Notifications;

use App\Platform\Money\Money;
use App\Platform\Notifications\Contracts\ActiveStudentCount;
use App\Platform\Settings\RequestMemo;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The current school's SMS meter (sms_usage_monthly, by the school's local month) and its cap (D31, ruling R3).
 *
 * Both the meter and the cap are in SMS segments, the unit a gateway bills (a long or non-Latin text is several).
 * What counts: every SMS segment the Notifier queued, sent or failed (a gateway may charge for a failed attempt);
 * never a skipped one, and never a login code (Identity sends those itself). record() and rebuild() share that rule,
 * so a rebuild equals the meter kept send by send. The cap is remembered per school for the request or job
 * (scoped); the count never is.
 */
final class SmsUsage implements RequestMemo
{
    /** @var array<string, int> school id => cap */
    private array $caps = [];

    public function __construct(
        private readonly CurrentSchool $current,
        private readonly SchoolClock $clock,
        private readonly ActiveStudentCount $students,
    ) {}

    /** Adds $segments and $cost to the month of $at (default now). Runs in the send transaction. */
    public function record(int $segments, Money $cost, ?DateTimeInterface $at = null): void
    {
        DB::statement(
            'insert into sms_usage_monthly as u (id, school_id, month, count, cost_amount, created_at, updated_at)
             values (?, ?, ?, ?, ?, now(), now())
             on conflict (school_id, month)
             do update set count = u.count + excluded.count, cost_amount = u.cost_amount + excluded.cost_amount, updated_at = now()',
            [(string) Str::uuid7(), $this->current->require()->id, $this->monthOf($at)->toDateString(), $segments, $cost->chhetrum],
        );
    }

    /** The segments metered so far in the school's current month. */
    public function sentThisMonth(): int
    {
        return $this->read($this->clock->now())['count'] ?? 0;
    }

    /**
     * The month's count with its row locked until the transaction ends, so a cap check and the send it allows are
     * one step: two sends at once cannot both take the last place.
     *
     * @internal for the Notifier
     */
    public function lockMonth(DateTimeInterface $at): int
    {
        return $this->lockedRow($this->monthOf($at))['count'];
    }

    /**
     * The school's monthly cap: the owner's number on the schools row, else the default rate x its active students,
     * worked out now (never stored, so it follows the roll). No active students and no number: 0.
     */
    public function cap(): int
    {
        $school = $this->current->require();

        if (! isset($this->caps[$school->id])) {
            $fixed = School::query()->whereKey($school->id)->value('sms_monthly_cap');
            $this->caps[$school->id] = is_int($fixed) ? $fixed : self::rate() * $this->students->current();
        }

        return $this->caps[$school->id];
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
     * @return array{stored: array{count: int, cost: int}, rebuilt: array{count: int, cost: int}}
     */
    public function rebuild(DateTimeInterface $at): array
    {
        $month = $this->monthOf($at);

        return DB::transaction(function () use ($month): array {
            $stored = $this->read($month, lock: true);
            $rebuilt = $this->fromDeliveries($month);

            if ($stored === null) {
                if ($rebuilt === ['count' => 0, 'cost' => 0]) {
                    return ['stored' => $rebuilt, 'rebuilt' => $rebuilt];
                }

                // A first send may be creating the row right now: create it (or wait for that one), lock it, count again.
                $this->insertEmpty($month);
                $stored = $this->read($month, lock: true) ?? ['count' => 0, 'cost' => 0];
                $rebuilt = $this->fromDeliveries($month);
            }

            DB::update(
                'update sms_usage_monthly set count = ?, cost_amount = ?, updated_at = now() where month = ?',
                [$rebuilt['count'], $rebuilt['cost'], $month->toDateString()],
            );

            return ['stored' => $stored, 'rebuilt' => $rebuilt];
        });
    }

    /**
     * The meter's count and cost for the month holding $at (any instant in the school's local month), or null when
     * the month has no row. $lock holds the row until the transaction ends.
     *
     * @return array{count: int, cost: int}|null
     */
    public function read(DateTimeInterface $at, bool $lock = false): ?array
    {
        $row = DB::selectOne(
            'select count, cost_amount as cost from sms_usage_monthly where month = ?'.($lock ? ' for update' : ''),
            [$this->monthOf($at)->toDateString()],
        );

        return $row === null ? null : ['count' => self::int($row, 'count'), 'cost' => self::int($row, 'cost')];
    }

    /** @return array{count: int, cost: int} what the month's deliveries add up to (record()'s rule) */
    private function fromDeliveries(CarbonImmutable $month): array
    {
        $row = DB::selectOne(
            'select coalesce(sum(segments), 0) as count, coalesce(sum(cost_amount), 0) as cost
               from notification_deliveries
              where channel = ? and status <> ? and created_at >= ? and created_at < ?',
            [Channel::Sms->value, DeliveryStatus::SkippedCap->value, $month->setTimezone('UTC'), $month->addMonth()->setTimezone('UTC')],
        );

        return ['count' => self::int($row, 'count'), 'cost' => self::int($row, 'cost')];
    }

    private function insertEmpty(CarbonImmutable $month): void
    {
        DB::statement(
            'insert into sms_usage_monthly (id, school_id, month, count, cost_amount, created_at, updated_at)
             values (?, ?, ?, 0, 0, now(), now()) on conflict (school_id, month) do nothing',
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

    /** @return array{count: int, cost: int} */
    private function lockedRow(CarbonImmutable $month): array
    {
        $this->insertEmpty($month);

        return $this->read($month, lock: true) ?? ['count' => 0, 'cost' => 0];
    }

    private static function int(mixed $row, string $column): int
    {
        $value = is_object($row) ? ($row->{$column} ?? 0) : 0;

        return is_numeric($value) ? (int) $value : 0;
    }
}
