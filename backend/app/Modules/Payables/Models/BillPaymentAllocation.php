<?php

declare(strict_types=1);

namespace App\Modules\Payables\Models;

use App\Modules\Payables\Database\Factories\BillPaymentAllocationFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How much of one bill a payment paid (design 3.9; plan E3): insert-only, never changed or removed. It counts against
 * its bill while its payment stands (BillReads::paidOn(), BillTriggers::withinBill); a voided payment's allocations stay
 * and stop counting.
 *
 * @property string $id
 * @property string $school_id
 * @property string $bill_payment_id
 * @property string $bill_id
 * @property Money $amount
 * @property-read BillPayment $payment
 * @property-read Bill $bill
 */
#[Fillable(['bill_payment_id', 'bill_id', 'amount'])]
#[Classified(DataClass::Fact)]
#[UseFactory(BillPaymentAllocationFactory::class)]
class BillPaymentAllocation extends Model
{
    /** @use HasFactory<BillPaymentAllocationFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'bill_payment_allocations';

    /** @return BelongsTo<BillPayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(BillPayment::class, 'bill_payment_id');
    }

    /** @return BelongsTo<Bill, $this> */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => MoneyCast::class];
    }
}
