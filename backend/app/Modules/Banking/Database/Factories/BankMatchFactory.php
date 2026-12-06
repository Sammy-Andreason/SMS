<?php

declare(strict_types=1);

namespace App\Modules\Banking\Database\Factories;

use App\Modules\Banking\MatchMethod;
use App\Modules\Banking\MatchStatus;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Database\Factories\JournalLineFactory;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A match made by hand of a new bank's statement line of Nu. 1,000 in, against a debit of Nu. 1,000 on the bank's
 * ledger account in a new factory journal (the Ledger's factory), confirmed. MatchByHand is what makes a real one.
 *
 * @extends Factory<BankMatch>
 */
class BankMatchFactory extends Factory
{
    protected $model = BankMatch::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bank_account_id' => fn (): string => BankAccountFactory::new()->createOne()->id,
            'ledger_account_id' => fn (array $attributes): string => BankAccount::query()->whereKey($attributes['bank_account_id'])->firstOrFail()->ledger_account_id,
            'bank_statement_line_id' => fn (array $attributes): string => BankStatementLineFactory::new()->createOne([
                'bank_statement_id' => BankStatementFactory::new()->createOne(['bank_account_id' => $attributes['bank_account_id']])->id,
                'bank_account_id' => $attributes['bank_account_id'],
                'money_in_amount' => Money::ngultrum(1000),
            ])->id,
            'side' => Side::Debit->value,
            'journal_line_id' => fn (array $attributes): string => JournalLineFactory::new()->createOne(['account_id' => $attributes['ledger_account_id'], 'debit_amount' => Money::ngultrum(1000)])->id,
            'amount' => Money::ngultrum(1000),
            'method' => MatchMethod::Manual,
            'status' => MatchStatus::Confirmed,
            'confirmed_by_user_id' => fn (): string => User::factory()->createOne()->id,
            'confirmed_at' => now(),
        ];
    }
}
