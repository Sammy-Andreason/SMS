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
 * @property string $by_user_id
 * @property-read FeeCharge $charge
 * @property-read FeeConcession|null $concession
 */
#[Fillable(['fee_charge_id', 'kind', 'amount', 'effective_on', 'reason', 'fee_concession_id', 'fee_adjustment_request_id', 'reverses_adjustment_id', 'by_user_id'])]
#[Classified(DataClass::Fact)]
#[UseFactory(FeeChargeAdjustmentFactory::class)]
class FeeChargeAdjustment extends Model
{
    /** @use HasFactory<FeeChargeAdjustmentFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'fee_charge_adjustments';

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
        ];
    }
}
