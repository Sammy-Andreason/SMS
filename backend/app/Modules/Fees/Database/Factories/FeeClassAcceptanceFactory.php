<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeClassAcceptance;
use App\Platform\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A new charge (FeeChargeFactory's) accepted for its enrolment's class, by a new user.
 *
 * @extends Factory<FeeClassAcceptance>
 */
class FeeClassAcceptanceFactory extends Factory
{
    protected $model = FeeClassAcceptance::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fee_charge_id' => fn (): string => FeeChargeFactory::new()->createOne()->id,
            'class_id' => fn (array $attributes): string => FeeCharge::query()->with('enrolment')->whereKey($attributes['fee_charge_id'])->firstOrFail()->enrolment->class_id,
            'reason' => 'The price of the class first enrolled in stands',
            'by_user_id' => fn (): string => User::factory()->createOne()->id,
        ];
    }
}
