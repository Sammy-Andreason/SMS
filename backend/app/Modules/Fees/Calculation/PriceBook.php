<?php

declare(strict_types=1);

namespace App\Modules\Fees\Calculation;

use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Support\DiscountRate;
use Carbon\CarbonImmutable;

/**
 * Which price applies (design 3.3, ARCHITECTURE 3.8): for a charge covering months from $month, the published
 * version with the greatest effective month on or before it, alone: a version holds the whole price list, so a head
 * it does not price is not charged, whatever an earlier version said. Within it, a line for the student's class
 * overrides the every-class line. Pure: built from PriceVersions (Support\SchedulePrices loads them).
 */
final readonly class PriceBook
{
    /** @var list<PriceVersion> latest first */
    private array $versions;

    /**
     * @param  list<PriceVersion>  $versions  in any order
     */
    public function __construct(array $versions)
    {
        usort($versions, fn (PriceVersion $a, PriceVersion $b): int => $b->effectiveFrom <=> $a->effectiveFrom);
        $this->versions = $versions;
    }

    /** The price of $headId for $classId in $month, or null: no version in force, or none priced in it. */
    public function unitPrice(string $headId, string $classId, CarbonImmutable $month): ?PricedLine
    {
        return $this->inForce($month)?->line($headId, $classId);
    }

    /**
     * The plan's discount rate in $month (none when no version is in force), as numeric(9,6) gives it back
     * (DiscountRate::normalise): a fallback '0' and a stored '0.000000' are one rate wherever they are compared
     * (InstalmentAmount::alike splits runs by it; phase C re-review R2, made at the source).
     */
    public function discountRate(FeePlan $plan, CarbonImmutable $month): string
    {
        return DiscountRate::normalise($this->inForce($month)?->rate($plan) ?? '0');
    }

    /**
     * The plan's pay-by days in $month (pilot plan F2.1): set, a charge of the plan is issued at the full price and
     * carries its discount as an offer; null (no version in force, no term, or none set), the discount is taken at issue.
     */
    public function payByDays(FeePlan $plan, CarbonImmutable $month): ?int
    {
        return $this->inForce($month)?->payByDays($plan);
    }

    private function inForce(CarbonImmutable $month): ?PriceVersion
    {
        foreach ($this->versions as $version) {
            if ($version->effectiveFrom <= $month) {
                return $version;
            }
        }

        return null;
    }
}
