<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\ScheduleStatus;
use App\Modules\School\Database\Factories\AcademicYearFactory;
use App\Modules\School\Models\AcademicYear;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A draft version of a new academic year of the current school, dated from the year's first month.
 *
 * @extends Factory<FeeScheduleVersion>
 */
class FeeScheduleVersionFactory extends Factory
{
    protected $model = FeeScheduleVersion::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'academic_year_id' => fn (): string => AcademicYearFactory::new()->createOne()->id,
            'effective_from' => fn (array $attributes): string => AcademicYear::query()->whereKey($attributes['academic_year_id'])->firstOrFail()->starts_on->startOfMonth()->toDateString(),
            'status' => ScheduleStatus::Draft,
            'published_at' => null,
            'published_by_user_id' => null,
        ];
    }
}
