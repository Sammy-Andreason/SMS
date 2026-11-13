<?php

declare(strict_types=1);

namespace App\Modules\School\Database\Factories;

use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Each call gets a different calendar year (from 2100), so two made in one school never overlap.
 *
 * @extends Factory<AcademicYear>
 */
class AcademicYearFactory extends Factory
{
    protected $model = AcademicYear::class;

    private static int $next = 2100;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $year = self::$next++;

        return [
            'name' => (string) $year,
            'starts_on' => "{$year}-03-01",
            'ends_on' => "{$year}-12-15",
            'status' => AcademicYearStatus::Upcoming,
        ];
    }

    public function current(): static
    {
        return $this->state(['status' => AcademicYearStatus::Current]);
    }

    public function closed(): static
    {
        return $this->state(['status' => AcademicYearStatus::Closed]);
    }
}
