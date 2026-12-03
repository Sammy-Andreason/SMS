<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\Calculation\Input\ChargeFacts;
use App\Modules\Fees\Calculation\Input\FeeConcessionFacts;
use App\Modules\Fees\Calculation\Input\InForceAdjustment;
use App\Modules\Fees\Calculation\Input\InForceAllocation;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeConcession;
use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;
use App\Platform\Settings\Settings;

/**
 * One charge as it is now, for cancelling or writing it off (C10a), read under the caller's fee enrolment locks:
 * its adjustments in force (in the order made), its allocations in force (newest first: the order a cancellation
 * releases them in), the concessions its concession adjustments applied, and the school's rounding (facts()); and
 * its request still waiting, if any (openRequest()); and each concession as it was issued on it (issuedConcessions(),
 * for a re-issue).
 */
final class ChargeState
{
    public static function facts(FeeCharge $charge): ChargeFacts
    {
        $adjustments = Outstanding::inForce()->where('fee_charge_adjustments.fee_charge_id', $charge->id)->orderBy('fee_charge_adjustments.id')->get();
        $allocations = Outstanding::allocationsInForce()->where('fee_allocations.fee_charge_id', $charge->id)->orderByDesc('fee_allocations.id')->get();
        $concessionIds = $adjustments->where('kind', AdjustmentKind::Concession)->pluck('fee_concession_id')->filter()->unique()->values()->all();

        $concessions = [];
        foreach (FeeConcession::query()->whereIn('id', $concessionIds)->get() as $concession) {
            $concessions[$concession->id] = new FeeConcessionFacts($concession->id, $concession->fee_head_id, $concession->method, $concession->rate, $concession->amount, $concession->from_month, $concession->to_month);
        }

        return new ChargeFacts(
            $charge->fee_head_id,
            $charge->basis,
            $charge->amount,
            $charge->months,
            $charge->covers_from,
            $charge->covers_to,
            $charge->issued_on,
            array_values($adjustments->map(fn (FeeChargeAdjustment $row): InForceAdjustment => new InForceAdjustment($row->id, $row->kind, $row->amount, $row->fee_concession_id, $row->leaving_to))->all()),
            array_values($allocations->map(fn (FeeAllocation $row): InForceAllocation => new InForceAllocation($row->id, $row->amount))->all()),
            $concessions,
            RoundingMode::from(app(Settings::class)->string('fees.rounding')),
        );
    }

    /**
     * Each concession the charge was given, as it was issued on it: the amount of its first concession adjustment
     * (dues generation's, before any cancellation wrote it again), by concession id; reversed ones too. What a
     * re-issue gives back (LeaverSettlement::reissue(), review M9: not the concession as it is now).
     *
     * @return array<string, Money>
     */
    public static function issuedConcessions(FeeCharge $charge): array
    {
        $issued = [];
        foreach (FeeChargeAdjustment::query()->where('fee_charge_id', $charge->id)->where('kind', AdjustmentKind::Concession)->whereNull('reverses_adjustment_id')->orderBy('id')->get() as $adjustment) {
            $issued[(string) $adjustment->fee_concession_id] ??= $adjustment->amount;
        }

        return $issued;
    }

    /** The charge's request still waiting for a decision (at most one), or null. */
    public static function openRequest(FeeCharge $charge): ?FeeAdjustmentRequest
    {
        return FeeAdjustmentRequest::query()->where('fee_charge_id', $charge->id)->where('status', AdjustmentRequestStatus::Submitted)->first();
    }
}
