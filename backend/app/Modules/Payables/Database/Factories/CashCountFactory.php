<?php

declare(strict_types=1);

namespace App\Modules\Payables\Database\Factories;

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Database\Factories\LedgerAccountFactory;
use App\Modules\Payables\Models\CashCount;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A count of Nu. 9,150 in a new petty cash account on 30 November 2026, as its ledger held, by a new user.
 * RecordCashCount is what records a real one, reading the ledger.
 *
 * @extends Factory<CashCount>
 */
class CashCountFactory extends Factory
{
    protected $model = CashCount::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'money_account_id' => fn (): string => LedgerAccountFactory::new()->createOne(['type' => AccountType::Asset, 'money_kind' => MoneyKind::PettyCash])->id,
            'counted_on' => '2026-11-30',
            'counted_amount' => Money::ngultrum(9_150),
            'ledger_amount' => Money::ngultrum(9_150),
            'counted_by_user_id' => fn (): string => User::factory()->createOne()->id,
        ];
    }
}
