<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Models\LedgerAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A postable expense account with a code no template account has (7000 up).
 *
 * @extends Factory<LedgerAccount>
 */
class LedgerAccountFactory extends Factory
{
    protected $model = LedgerAccount::class;

    private static int $next = 7000;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $code = (string) self::$next++;

        return [
            'code' => $code,
            'name' => "Account {$code}",
            'type' => AccountType::Expense,
            'parent_id' => null,
            'is_postable' => true,
            'is_control' => false,
            'party_kind' => null,
            'system_key' => null,
            'money_kind' => null,
            'cash_flow_activity' => null,
            'archived_at' => null,
        ];
    }
}
