<?php

declare(strict_types=1);

namespace App\Modules\Payables\Database\Factories;

use App\Modules\Payables\Models\BillLine;
use App\Modules\Payables\Queries\FactoryAccounts;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Line 1 of a new draft bill: Nu. 4,500 of printer paper on a new expense account, the whole of the bill.
 *
 * @extends Factory<BillLine>
 */
class BillLineFactory extends Factory
{
    protected $model = BillLine::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bill_id' => BillFactory::new(),
            'line_no' => 1,
            'expense_account_id' => fn (): string => FactoryAccounts::expense(),
            'description' => 'Printer paper',
            'amount' => Money::ngultrum(4_500),
        ];
    }
}
