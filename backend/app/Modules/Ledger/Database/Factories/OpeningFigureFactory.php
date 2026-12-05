<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Models\OpeningFigure;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An opening figure of Nu. 1,000 on the debit side of a new account of the current school (tests only).
 *
 * @extends Factory<OpeningFigure>
 */
class OpeningFigureFactory extends Factory
{
    protected $model = OpeningFigure::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['account_id' => LedgerAccount::factory(), 'debit_amount' => Money::ngultrum(1_000), 'credit_amount' => Money::zero()];
    }
}
