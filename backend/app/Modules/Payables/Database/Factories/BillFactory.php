<?php

declare(strict_types=1);

namespace App\Modules\Payables\Database\Factories;

use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A draft bill of Nu. 4,500 from a new supplier, dated 10 November 2026 and due the same day, with no photo. Its lines
 * (BillLineFactory) are the caller's: the database checks at commit that it has some and that they add up to it
 * (linesSumTo). SaveBill is what writes a real one.
 *
 * @extends Factory<Bill>
 */
class BillFactory extends Factory
{
    protected $model = Bill::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'supplier_id' => SupplierFactory::new(),
            'supplier_bill_no' => null,
            'bill_date' => '2026-11-10',
            'due_on' => '2026-11-10',
            'description' => 'Stationery for the office',
            'total_amount' => Money::ngultrum(4_500),
            'photo_file_id' => null,
            'status' => BillStatus::Draft,
        ];
    }
}
