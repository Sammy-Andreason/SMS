<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\Models\FeeScheduleLine;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Nu. 1,000 for every class, for a new head, in a new draft version.
 *
 * @extends Factory<FeeScheduleLine>
 */
class FeeScheduleLineFactory extends Factory
{
    protected $model = FeeScheduleLine::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fee_schedule_version_id' => fn (): string => FeeScheduleVersionFactory::new()->createOne()->id,
            'fee_head_id' => fn (): string => FeeHeadFactory::new()->createOne()->id,
            'class_id' => null,
            'amount' => Money::ngultrum(1_000),
        ];
    }
}
