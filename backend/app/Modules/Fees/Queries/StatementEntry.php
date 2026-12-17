<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Calculation\CalendarDay;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * One fee row of a student's, before StudentStatement orders them and runs the balance (simplify C12 #11): its day
 * (a calendar day), kind, what it says, its document's number, what it adds or takes off, the id of its own row,
 * whether it is a memo (moves nothing), and the key it sorts by: the day, the kind's order on a day, the row's id.
 */
final readonly class StatementEntry
{
    /** The order of rows posted on one day. */
    private const array ORDER = [
        'charge' => 0, 'concession' => 1, 'plan_discount' => 2, 'cancellation' => 3, 'write_off' => 4, 'adjustment_reversed' => 5,
        'payment' => 6, 'payment_voided' => 7, 'refund_paid' => 8, 'refund_voided' => 9, 'refund_held' => 10,
    ];

    public CarbonImmutable $on;

    /** @var array{string, int, string} */
    public array $sortKey;

    private function __construct(CarbonImmutable $on, public string $kind, public string $description, public ?string $reference, public Money $debit, public Money $credit, string $id, public bool $memo)
    {
        $this->on = CalendarDay::of($on);
        $this->sortKey = [$this->on->toDateString(), self::ORDER[$kind] ?? count(self::ORDER), $id];
    }

    public static function debit(CarbonImmutable $on, string $kind, string $description, ?string $reference, Money $amount, string $id): self
    {
        return new self($on, $kind, $description, $reference, $amount, Money::zero(), $id, false);
    }

    public static function credit(CarbonImmutable $on, string $kind, string $description, ?string $reference, Money $amount, string $id): self
    {
        return new self($on, $kind, $description, $reference, Money::zero(), $amount, $id, false);
    }

    public static function memo(CarbonImmutable $on, string $kind, string $description, string $id): self
    {
        return new self($on, $kind, $description, null, Money::zero(), Money::zero(), $id, true);
    }
}
