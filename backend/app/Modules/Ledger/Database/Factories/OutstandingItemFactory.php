<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\Models\OutstandingItem;
use App\Modules\Ledger\OutstandingDirection;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A cheque of Nu. 1,000 not yet presented, on a new list, with no journal (tests only).
 *
 * @extends Factory<OutstandingItem>
 */
class OutstandingItemFactory extends Factory
{
    protected $model = OutstandingItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'outstanding_list_id' => OutstandingListFactory::new(),
            'line_no' => 1,
            'item_date' => '2026-12-28',
            'reference' => 'CHQ-1',
            'description' => 'Cheque to a supplier',
            'direction' => OutstandingDirection::Out,
            'amount' => Money::ngultrum(1_000),
        ];
    }
}
