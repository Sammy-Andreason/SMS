<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Database\Factories;

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\LedgerPeriodEvent;
use App\Modules\Ledger\PeriodAction;
use App\Platform\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A close of a new factory period.
 *
 * @extends Factory<LedgerPeriodEvent>
 */
class LedgerPeriodEventFactory extends Factory
{
    protected $model = LedgerPeriodEvent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fiscal_period_id' => FiscalPeriod::factory(),
            'action' => PeriodAction::Closed,
            'reason' => null,
            'by_user_id' => User::factory(),
            'at' => now(),
        ];
    }
}
