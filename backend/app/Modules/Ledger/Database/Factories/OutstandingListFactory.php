<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Models\OutstandingList;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A list on a new account of a statement balance of Nu. 1,000, by a new user, now, with no items or journals (tests
 * only). RecordOutstandingItems is what makes a real one.
 *
 * @extends Factory<OutstandingList>
 */
class OutstandingListFactory extends Factory
{
    protected $model = OutstandingList::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'account_id' => LedgerAccountFactory::new(),
            'statement_amount' => Money::ngultrum(1_000),
            'statement_side' => Side::Debit,
            'recorded_by_user_id' => User::factory(),
            'recorded_at' => now(),
        ];
    }
}
