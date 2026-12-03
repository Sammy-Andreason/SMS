<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Database\Factories\FeeChargeAdjustmentFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What reduces a charge (design 3.6): a concession written with the charge (dues generation, C6), a cancellation or
 * a write-off (C10a), of a positive amount, effective on a day, with its reason and who made it (for a concession,
 * the principal who approved it). Insert-only (a Fact): never changed or removed, so it is not Auditable; its journal
 * (P3, `fees.adjustment`, its id, `applied`) is its record. Undone, once, by a row that reverses it. In force while
 * it reverses nothing and nothing reverses it; Queries\Outstanding subtracts those, and the database keeps their sum
 * within the charge (SettlementTriggers).
 *
 * @property string $id
 * @property string $school_id
 * @property string $fee_charge_id
 * @property AdjustmentKind $kind
 * @property Money $amount
 * @property CarbonImmutable $effective_on
 * @property string $reason
 * @property string|null $fee_concession_id
 * @property string|null $fee_adjustment_request_id
 * @property string|null $reverses_adjustment_id
 * @property CarbonImmutable|null $months_from a cancellation by month's first month (it took the months from it to the charge's last)
 * @property CarbonImmutable|null $leaving_from a leaver's settlement (or a re-issue's months away): the first month it took, whole or in part
 * @property CarbonImmutable|null $leaving_to a re-issue's months away: the last month it took (null: to the charge's last)
 * @property CarbonImmutable|null $left_on a leaver's settlement: the day the student left (C11 fix round 2)
 * @property string $by_user_id
 * @property-read FeeCharge $charge
 * @property-read FeeConcession|null $concession
 */
#[Fillable(['fee_charge_id', 'kind', 'amount', 'effective_on', 'reason', 'fee_concession_id', 'fee_adjustment_request_id', 'reverses_adjustment_id', 'by_user_id', 'months_from', 'leaving_from', 'leaving_to', 'left_on'])]
#[Classified(DataClass::Fact)]
#[UseFactory(FeeChargeAdjustmentFactory::class)]
class FeeChargeAdjustment extends Model
{
    /** @use HasFactory<FeeChargeAdjustmentFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'fee_charge_adjustments';

    /**
     * An adjustment of $chargeId inserted now (under $id when given): of $kind and $amount, effective on $on, with
     * $reason, by $userId; a concession's names its concession, an approval's its request. The one builder of the
     * row: CancelCharge, WriteOffCharge and ReverseAdjustment (reversal()) go through it; the caller posts its journal.
     * A cancellation by month names its first month ($monthsFrom, C11); a leaver's settlement its mark ($leaving: the
     * first month taken, and for a re-issue's months away the last).
     *
     * @param  array{0: CarbonImmutable, 1?: CarbonImmutable}|null  $leaving
     */
    public static function record(string $chargeId, AdjustmentKind $kind, Money $amount, CarbonImmutable $on, string $reason, string $userId, ?string $id = null, ?string $concessionId = null, ?FeeAdjustmentRequest $request = null, ?self $reverses = null, ?CarbonImmutable $monthsFrom = null, ?array $leaving = null, ?CarbonImmutable $leftOn = null): self
    {
        $adjustment = new self([
            'fee_charge_id' => $chargeId,
            'kind' => $kind,
            'amount' => $amount,
            'effective_on' => $on->toDateString(),
            'reason' => $reason,
            'fee_concession_id' => $concessionId,
            'fee_adjustment_request_id' => $request?->id,
            'reverses_adjustment_id' => $reverses?->id,
            'by_user_id' => $userId,
            'months_from' => $monthsFrom?->toDateString(),
            'leaving_from' => isset($leaving[0]) ? $leaving[0]->toDateString() : null,
            'leaving_to' => isset($leaving[1]) ? $leaving[1]->toDateString() : null,
            'left_on' => $leftOn?->toDateString(),
        ]);
        if ($id !== null) {
            $adjustment->id = $id;
        }
        $adjustment->save();

        return $adjustment;
    }

    /** The row undoing this one, whole, on $on: its charge, kind, concession and amount copied (review C6 M6). */
    public function reversal(CarbonImmutable $on, string $reason, string $userId): self
    {
        return self::record($this->fee_charge_id, $this->kind, $this->amount, $on, $reason, $userId, concessionId: $this->fee_concession_id, reverses: $this);
    }

    /** @return BelongsTo<FeeCharge, $this> */
    public function charge(): BelongsTo
    {
        return $this->belongsTo(FeeCharge::class, 'fee_charge_id');
    }

    /** @return BelongsTo<FeeConcession, $this> */
    public function concession(): BelongsTo
    {
        return $this->belongsTo(FeeConcession::class, 'fee_concession_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => AdjustmentKind::class,
            'amount' => MoneyCast::class,
            'effective_on' => 'immutable_date',
            'months_from' => 'immutable_date',
            'leaving_from' => 'immutable_date',
            'leaving_to' => 'immutable_date',
            'left_on' => 'immutable_date',
        ];
    }
}
