<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\LedgerAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A mapping of a key no module uses to a new account of the current school.
 *
 * @extends Factory<AccountMapping>
 */
class AccountMappingFactory extends Factory
{
    protected $model = AccountMapping::class;

    private static int $next = 1;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['mapping_key' => 'tests.mapping_'.self::$next++, 'account_id' => LedgerAccount::factory()];
    }
}
