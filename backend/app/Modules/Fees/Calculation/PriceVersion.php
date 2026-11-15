<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Modules\Fees\FeePlan;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * One published fee schedule version as PriceBook reads it (design 3.3): the first month it applies to, its lines
 * (a null class is every class) and its plan discount rates (numeric(9,6) strings, by FeePlan value). Built by
 * Support\SchedulePrices from the database; no database access here.
 */
final readonly class PriceVersion
{
    /**
     * @param  list<array{id: string, head_id: string, class_id: string|null, amount: Money}>  $lines
     * @param  array<string, string>  $rates  FeePlan value => discount rate
     */
    public function __construct(
        public CarbonImmutable $effectiveFrom,
        public array $lines,
        public array $rates,
    ) {}

    /** $head's line for $classId, or failing that its every-class line; null when the version prices neither. */
    public function line(string $headId, string $classId): ?PricedLine
    {
        $everyClass = null;

        foreach ($this->lines as $line) {
            if ($line['head_id'] !== $headId) {
                continue;
            }

            if ($line['class_id'] === $classId) {
                return new PricedLine($line['id'], $line['amount']);
            }

            if ($line['class_id'] === null) {
                $everyClass = new PricedLine($line['id'], $line['amount']);
            }
        }

        return $everyClass;
    }

    /** The plan's discount rate; a plan with no term has none ('0'). */
    public function rate(FeePlan $plan): string
    {
        return $this->rates[$plan->value] ?? '0';
    }
}
