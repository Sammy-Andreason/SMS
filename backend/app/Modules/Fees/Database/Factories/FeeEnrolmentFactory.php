<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\PeriodKind;
use App\Modules\People\Database\Factories\EnrolmentFactory;
use App\Modules\People\Models\Enrolment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A new enrolment's fee side, on the defaults: billed the twelve months from the month it joined, full year.
 *
 * @extends Factory<FeeEnrolment>
 */
class FeeEnrolmentFactory extends Factory
{
    protected $model = FeeEnrolment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $joined = fn (array $attributes): CarbonImmutable => CarbonImmutable::parse(Enrolment::query()->whereKey($attributes['enrolment_id'])->firstOrFail()->joined_on->toDateString())->startOfMonth();

        return [
            'enrolment_id' => fn (): string => EnrolmentFactory::new()->createOne()->id,
            'billing_from' => fn (array $attributes): string => $joined($attributes)->toDateString(),
            'billing_to' => fn (array $attributes): string => $joined($attributes)->addMonths(11)->endOfMonth()->toDateString(),
            'period_kind' => PeriodKind::FullYear,
            'confirmed_by_user_id' => null,
            'note' => null,
        ];
    }
}
