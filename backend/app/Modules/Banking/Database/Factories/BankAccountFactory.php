<?php

declare(strict_types=1);

namespace App\Modules\Banking\Database\Factories;

use App\Modules\Banking\Models\BankAccount;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Database\Factories\LedgerAccountFactory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The details of a new bank account of the chart, with no number. EnsureBankAccounts is what makes a real one.
 *
 * @extends Factory<BankAccount>
 */
class BankAccountFactory extends Factory
{
    protected $model = BankAccount::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ledger_account_id' => fn (): string => LedgerAccountFactory::new()->createOne(['type' => AccountType::Asset, 'money_kind' => MoneyKind::Bank])->id,
            'bank_name' => 'Bank of Bhutan',
            'parser_key' => 'mapped',
            'parser_options' => [],
        ];
    }
}
