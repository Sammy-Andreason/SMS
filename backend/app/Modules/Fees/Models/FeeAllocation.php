<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeeAllocationFactory;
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
 * An amount of a payment line's money settling one charge of the same student (design 3.6, 3.8): at receipt
 * (RecordPayment) or later from advance (C7b). Insert-only (a Fact): never changed or removed, so it is not
 * Auditable; undone, once and whole, by a row that releases it (C9). In force while it releases nothing and nothing
 * releases it; Queries\Outstanding takes those off what is owed, and the database keeps them within the charge and
 * within the line (SettlementTriggers).
 *
 * @property string $id
 * @property string $school_id
 * @property string $fee_payment_line_id
 * @property string $fee_charge_id
 * @property Money $amount
 * @property CarbonImmutable $allocated_on
 * @property bool $at_receipt
 * @property string|null $releases_allocation_id
 * @property string $by_user_id
 * @property-read FeePaymentLine $line
 * @property-read FeeCharge $charge
 */
#[Fillable(['fee_payment_line_id', 'fee_charge_id', 'amount', 'allocated_on', 'at_receipt', 'releases_allocation_id', 'by_user_id'])]
#[Classified(DataClass::Fact)]
#[UseFactory(FeeAllocationFactory::class)]
class FeeAllocation extends Model
{
    /** @use HasFactory<FeeAllocationFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'fee_allocations';

    /**
     * The row that releases $allocation (design 3.6), inserted: the same line, charge and amount, released whole and
     * once (the unique index), on $on, by $userId; never at receipt. VoidPayment and ReleaseAllocation write it.
     */
    public static function releasing(self $allocation, CarbonImmutable $on, string $userId): self
    {
        return self::query()->create([
            'fee_payment_line_id' => $allocation->fee_payment_line_id,
            'fee_charge_id' => $allocation->fee_charge_id,
            'amount' => $allocation->amount,
            'allocated_on' => $on->toDateString(),
            'at_receipt' => false,
            'releases_allocation_id' => $allocation->id,
            'by_user_id' => $userId,
        ]);
    }

    /** @return BelongsTo<FeePaymentLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(FeePaymentLine::class, 'fee_payment_line_id');
    }

    /** @return BelongsTo<FeeCharge, $this> */
    public function charge(): BelongsTo
    {
        return $this->belongsTo(FeeCharge::class, 'fee_charge_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class,
            'allocated_on' => 'immutable_date',
            'at_receipt' => 'boolean',
        ];
    }
}
