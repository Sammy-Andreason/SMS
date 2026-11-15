<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Models\LedgerAccount;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A postable expense account with a code no template account has: `T` and six random letters, unique however many
 * a test makes (a Sequence restarts with each factory call, so two calls in one test would reuse a code).
 *
 * @extends Factory<LedgerAccount>
 */
class LedgerAccountFactory extends Factory
{
    protected $model = LedgerAccount::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $code = 'T'.Str::upper(Str::random(6));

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
