<?php

declare(strict_types=1);

namespace App\Modules\Banking\Database\Factories;

use App\Modules\Banking\AdjustmentDirection;
use App\Modules\Banking\Models\BankAdjustment;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Database\Factories\LedgerAccountFactory;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A bank charge of Nu. 150 on 30 November 2026, on a new bank account against a new expense account, by a new user.
 * RecordBankAdjustment is what records a real one, with its journal.
 *
 * @extends Factory<BankAdjustment>
 */
class BankAdjustmentFactory extends Factory
{
    protected $model = BankAdjustment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bank_ledger_account_id' => fn (): string => LedgerAccountFactory::new()->createOne(['type' => AccountType::Asset, 'money_kind' => MoneyKind::Bank])->id,
            'adjusted_on' => '2026-11-30',
            'entry_date' => '2026-11-30',
            'direction' => AdjustmentDirection::MoneyOut,
            'counter_account_id' => fn (): string => LedgerAccountFactory::new()->createOne(['type' => AccountType::Expense])->id,
            'amount' => Money::ngultrum(150),
            'description' => 'Service charge',
            'recorded_by_user_id' => fn (): string => User::factory()->createOne()->id,
            'recorded_at' => now(),
            'payload_hash' => fn (): string => hash('sha256', (string) Str::uuid7()),
        ];
    }
}
