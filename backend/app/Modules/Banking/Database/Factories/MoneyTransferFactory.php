<?php

declare(strict_types=1);

namespace App\Modules\Banking\Database\Factories;

use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Database\Factories\LedgerAccountFactory;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Nu. 40,000 of cash banked on 14 November 2026, from a new cash account to a new bank account, by a new user.
 * RecordTransfer is what records a real one, with its journal.
 *
 * @extends Factory<MoneyTransfer>
 */
class MoneyTransferFactory extends Factory
{
    protected $model = MoneyTransfer::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'from_account_id' => fn (): string => LedgerAccountFactory::new()->createOne(['type' => AccountType::Asset, 'money_kind' => MoneyKind::Cash])->id,
            'to_account_id' => fn (): string => LedgerAccountFactory::new()->createOne(['type' => AccountType::Asset, 'money_kind' => MoneyKind::Bank])->id,
            'transferred_on' => '2026-11-14',
            'entry_date' => '2026-11-14',
            'amount' => Money::ngultrum(40_000),
            'description' => 'Cash banked',
            'recorded_by_user_id' => fn (): string => User::factory()->createOne()->id,
            'recorded_at' => now(),
            'payload_hash' => fn (): string => hash('sha256', (string) Str::uuid7()),
        ];
    }
}
