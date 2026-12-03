<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Platform\Money\Money;

/**
 * One row of fee status (FeeStatus): a class, a section or a student ($id, $label; $students: how many students it
 * sums), and its figures over the year's charges: charged (the charges less their cancellations in force: a
 * cancellation is a credit note), concessions and write-offs in force, paid (allocations in force), outstanding (the
 * one less the others: what Queries\Outstanding says is owed), overdue (owed on charges past their due day and the
 * grace days, D4), and advance: what the books hold for its students (refunds paid are out: ties to the advance
 * account) and what they may still use (refunds asked for or approved are out too; C10b, carry 1).
 */
final readonly class FeeStatusRow
{
    public function __construct(
        public string $id,
        public string $label,
        public int $students,
        public Money $charged,
        public Money $concessions,
        public Money $writtenOff,
        public Money $paid,
        public Money $outstanding,
        public Money $overdue,
        public Money $advance,
        public Money $usableAdvance,
    ) {}

    /** An empty row named $label: the start of a total. */
    public static function none(string $id, string $label): self
    {
        return new self($id, $label, 0, Money::zero(), Money::zero(), Money::zero(), Money::zero(), Money::zero(), Money::zero(), Money::zero(), Money::zero());
    }

    /** This row with $other's figures added (a total; simplify C12 #12). */
    public function plus(self $other): self
    {
        return new self($this->id, $this->label, $this->students + $other->students, $this->charged->plus($other->charged), $this->concessions->plus($other->concessions),
            $this->writtenOff->plus($other->writtenOff), $this->paid->plus($other->paid), $this->outstanding->plus($other->outstanding), $this->overdue->plus($other->overdue),
            $this->advance->plus($other->advance), $this->usableAdvance->plus($other->usableAdvance));
    }

    /**
     * The row's money figures by column key, in the column order fee status shows and exports them (simplify C12 #12:
     * FeeStatusReport::columns() and the screen read the same).
     *
     * @return array<string, Money>
     */
    public function figures(): array
    {
        return [
            'charged' => $this->charged, 'concessions' => $this->concessions, 'written_off' => $this->writtenOff, 'paid' => $this->paid,
            'outstanding' => $this->outstanding, 'overdue' => $this->overdue, 'advance' => $this->advance, 'advance_usable' => $this->usableAdvance,
        ];
    }
}
