<?php

declare(strict_types=1);

namespace App\Modules\Banking\Database\Factories;

use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementLine;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A line of money in on a new statement, on its statement's bank account.
 *
 * @extends Factory<BankStatementLine>
 */
class BankStatementLineFactory extends Factory
{
    protected $model = BankStatementLine::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bank_statement_id' => fn (): string => BankStatementFactory::new()->createOne()->id,
            'bank_account_id' => fn (array $attributes): string => BankStatement::query()->whereKey($attributes['bank_statement_id'])->firstOrFail()->bank_account_id,
            'line_no' => 1,
            'txn_date' => '2026-11-05',
            'description' => 'Deposit',
            'money_in_amount' => Money::ngultrum(1000),
            'money_out_amount' => Money::zero(),
            'line_hash' => fn (): string => hash('sha256', (string) Str::uuid7()),
        ];
    }
}
