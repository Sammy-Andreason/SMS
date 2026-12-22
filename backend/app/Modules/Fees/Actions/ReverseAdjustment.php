<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Posting\AdjustmentJournal;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Undoes adjustments of a charge, each once and whole (design 3.6): a reversing row each (insert-only:
 * FeeChargeAdjustment::reversal(), the same charge, kind, concession and amount as the row it reverses, copied from
 * it and never from input, review C6 M6, which the database holds too by a foreign key carrying them;
 * `reverses_adjustment_id` unique), effective on $on, by $userId, and the mirror of each one's journal
 * (`Poster::reverse` of AdjustmentJournal's key, the journals read in one call) under the event `reversed`, dated
 * $on. A cancellation reverses a charge's concessions first (design 4.4); C11 reverses cancellations of a
 * re-admitted student's months.
 *
 * Runs inside its caller's transaction, under its caller's locks (the charge's fee enrolments, design 5.5 step 4,
 * and $on's month, step 7). It checks fees.charge.adjust or fees.cancellation.approve itself (review M2), as
 * ReleaseAllocation does, so no later caller writes a reversal for someone who may not.
 */
final readonly class ReverseAdjustment
{
    /** The source event of the reversed journal. */
    public const string EVENT = 'reversed';

    public function __construct(private Poster $poster, private SourceJournals $journals) {}

    public function handle(FeeChargeAdjustment $adjustment, CarbonImmutable $on, string $reason, string $userId): FeeChargeAdjustment
    {
        Transactions::requireTransaction('ReverseAdjustment::handle()');
        AccessContext::requireAny(FeesPermission::CHARGE_ADJUST, FeesPermission::CANCELLATION_APPROVE);

        return $this->reverseWithin($adjustment, $on, $reason, $userId);
    }

    /**
     * $adjustment reversed (its reversing row and the mirror of its journal, on $on) with no permission check of its
     * own (pilot plan F2.3, N11, R30): SettlePlanDiscount's taking back of a plan discount, which a void by a holder of
     * fees.payment.void alone may need. Inside the caller's transaction and locks, as all().
     */
    public function reverseWithin(FeeChargeAdjustment $adjustment, CarbonImmutable $on, string $reason, string $userId): FeeChargeAdjustment
    {
        return $this->reverseEach([$adjustment], $on, $reason, $userId)[0];
    }

    /**
     * @param  list<FeeChargeAdjustment>  $adjustments
     * @return list<FeeChargeAdjustment> the reversing rows, in the order given
     */
    public function all(array $adjustments, CarbonImmutable $on, string $reason, string $userId): array
    {
        Transactions::requireTransaction('ReverseAdjustment::handle()');
        AccessContext::requireAny(FeesPermission::CHARGE_ADJUST, FeesPermission::CANCELLATION_APPROVE);

        return $this->reverseEach($adjustments, $on, $reason, $userId);
    }

    /**
     * @param  list<FeeChargeAdjustment>  $adjustments
     * @return list<FeeChargeAdjustment>
     */
    private function reverseEach(array $adjustments, CarbonImmutable $on, string $reason, string $userId): array
    {
        Transactions::requireTransaction('ReverseAdjustment::reverseWithin()');
        $journals = $this->journals->journals(AdjustmentJournal::SOURCE_TYPE, array_map(fn (FeeChargeAdjustment $adjustment): string => $adjustment->id, $adjustments), AdjustmentJournal::EVENT);

        $reversals = [];
        foreach ($adjustments as $adjustment) {
            if ($adjustment->reverses_adjustment_id !== null) {
                throw new LogicException('A reversing adjustment is never reversed.');
            }
            $journal = $journals[$adjustment->id] ?? throw new LogicException("Adjustment {$adjustment->id} has no journal to reverse.");
            $reversals[] = $adjustment->reversal($on, $reason, $userId);
            $this->poster->reverse($journal, $on, $reason, self::EVENT);
        }

        return $reversals;
    }
}
