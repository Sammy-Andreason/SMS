<?php

declare(strict_types=1);

namespace App\Modules\Banking\Database\Factories;

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\Models\BankStatement;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A statement of a new bank account's details, of one line, its file a stored file of its own. ImportStatement is
 * what makes a real one, with its lines.
 *
 * @extends Factory<BankStatement>
 */
class BankStatementFactory extends Factory
{
    protected $model = BankStatement::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bank_account_id' => fn (): string => BankAccountFactory::new()->createOne()->id,
            'period_from' => '2026-11-01',
            'period_to' => '2026-11-30',
            'opening_balance_amount' => Money::zero(),
            'opening_sign' => BalanceSign::Credit,
            'closing_balance_amount' => Money::ngultrum(1000),
            'closing_sign' => BalanceSign::Credit,
            'file_id' => fn (): string => StoredFile::factory()->createOne()->id,
            'file_sha256' => fn (): string => hash('sha256', (string) Str::uuid7()),
            'imported_by_user_id' => fn (): string => User::factory()->createOne()->id,
            'imported_at' => now(),
            'line_count' => 1,
            'new_line_count' => 1,
        ];
    }
}
