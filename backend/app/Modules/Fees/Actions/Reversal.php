<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Ledger\Contracts\JournalRef;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * One journal VoidPayment's sorted pass reverses: the journal, the reversal's source event, the allocations it made
 * (their releases are dated with its reversal), the plan discount it takes back when it is a discount's P23
 * (SettlePlanDiscount::takeBack() posts it), and once dated (VoidPayment::inOrder()) the day it lands on.
 */
final readonly class Reversal
{
    /** @param  list<string>  $allocations */
    public function __construct(
        public JournalRef $journal,
        public string $event,
        public array $allocations = [],
        public ?FeeChargeAdjustment $discount = null,
        public ?CarbonImmutable $on = null,
    ) {}

    public function withDay(CarbonImmutable $on): self
    {
        return new self($this->journal, $this->event, $this->allocations, $this->discount, $on);
    }

    /** The day it lands on; only asked once it is dated. */
    public function day(): CarbonImmutable
    {
        return $this->on ?? throw new LogicException('A reversal is dated before it is ordered or posted.');
    }
}
