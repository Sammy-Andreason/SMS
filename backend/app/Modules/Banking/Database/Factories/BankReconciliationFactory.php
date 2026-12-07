<?php

declare(strict_types=1);

namespace App\Modules\Banking\Database\Factories;

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\Models\BankReconciliation;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A new bank's reconciliation as of 30 November 2026, books and statement both at Nu. 1,000 with nothing outstanding.
 * CompleteReconciliation is what makes a real one.
 *
 * @extends Factory<BankReconciliation>
 */
class BankReconciliationFactory extends Factory
{
    protected $model = BankReconciliation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bank_account_id' => fn (): string => BankAccountFactory::new()->createOne()->id,
            'as_of' => '2026-11-30',
            'statement_balance_amount' => Money::ngultrum(1000),
            'statement_sign' => BalanceSign::Credit,
            'ledger_balance_amount' => Money::ngultrum(1000),
            'ledger_sign' => BalanceSign::Credit,
            'uncleared_in_amount' => Money::zero(),
            'uncleared_out_amount' => Money::zero(),
            'unmatched_in_amount' => Money::zero(),
            'unmatched_out_amount' => Money::zero(),
            'difference_amount' => Money::zero(),
            'completed_by_user_id' => fn (): string => User::factory()->createOne()->id,
            'completed_at' => now(),
        ];
    }
}
