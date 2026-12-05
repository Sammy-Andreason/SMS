<?php

declare(strict_types=1);

namespace App\Modules\Payables\Database\Factories;

use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Models\BillPaymentAllocation;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Nu. 4,500 of a new payment on a new approved bill of the payment's supplier (BillTriggers::withinBill refuses any
 * other). The bill's lines are the caller's (linesSumTo, at commit).
 *
 * @extends Factory<BillPaymentAllocation>
 */
class BillPaymentAllocationFactory extends Factory
{
    protected $model = BillPaymentAllocation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bill_payment_id' => BillPaymentFactory::new(),
            'bill_id' => fn (array $attributes): string => BillFactory::new()->approved()->createOne([
                'supplier_id' => BillPayment::query()->whereKey($attributes['bill_payment_id'])->firstOrFail()->supplier_id,
            ])->id,
            'amount' => Money::ngultrum(4_500),
        ];
    }
}
