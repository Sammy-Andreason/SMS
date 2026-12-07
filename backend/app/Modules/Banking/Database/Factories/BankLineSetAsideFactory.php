<?php

declare(strict_types=1);

namespace App\Modules\Banking\Database\Factories;

use App\Modules\Banking\Models\BankLineSetAside;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A new bank's statement line of Nu. 1,000 in, set aside as imported twice. SetLineAside is what makes a real one.
 *
 * @extends Factory<BankLineSetAside>
 */
class BankLineSetAsideFactory extends Factory
{
    protected $model = BankLineSetAside::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bank_account_id' => fn (): string => BankAccountFactory::new()->createOne()->id,
            'bank_statement_line_id' => fn (array $attributes): string => BankStatementLineFactory::new()->createOne([
                'bank_statement_id' => BankStatementFactory::new()->createOne(['bank_account_id' => $attributes['bank_account_id']])->id,
                'bank_account_id' => $attributes['bank_account_id'],
                'money_in_amount' => Money::ngultrum(1000),
            ])->id,
            'reason' => 'Imported twice',
            'set_aside_by_user_id' => fn (): string => User::factory()->createOne()->id,
            'set_aside_at' => now(),
        ];
    }
}
