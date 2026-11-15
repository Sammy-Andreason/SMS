<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\School\Database\Factories\AcademicYearFactory;
use App\Modules\School\Models\AcademicYear;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use LogicException;

/**
 * The first monthly instalment of a new year: its first month, issued on the 1st and due on the 10th.
 *
 * @extends Factory<FeePlanInstalment>
 */
class FeePlanInstalmentFactory extends Factory
{
    protected $model = FeePlanInstalment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // Every date from covers_from, which reads the year once (the first of its first month).
        $month = fn (array $attributes): CarbonImmutable => CarbonImmutable::make($attributes['covers_from']) ?? throw new LogicException('covers_from is a date.');

        return [
            'academic_year_id' => fn (): string => AcademicYearFactory::new()->createOne()->id,
            'plan' => FeePlan::Monthly,
            'seq' => 1,
            'covers_from' => fn (array $attributes): string => CarbonImmutable::parse(AcademicYear::query()->whereKey($attributes['academic_year_id'])->firstOrFail()->starts_on->toDateString())->startOfMonth()->toDateString(),
            'covers_to' => fn (array $attributes): string => $month($attributes)->endOfMonth()->toDateString(),
            'issue_on' => fn (array $attributes): string => $month($attributes)->toDateString(),
            'due_on' => fn (array $attributes): string => $month($attributes)->setDay(10)->toDateString(),
        ];
    }
}
