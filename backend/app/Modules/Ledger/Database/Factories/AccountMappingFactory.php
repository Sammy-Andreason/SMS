<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\LedgerAccount;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A mapping of a random key no module uses to a new account of the current school.
 *
 * @extends Factory<AccountMapping>
 */
class AccountMappingFactory extends Factory
{
    protected $model = AccountMapping::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['mapping_key' => 'tests.'.Str::lower(Str::random(10)), 'account_id' => LedgerAccount::factory()];
    }
}
