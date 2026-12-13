<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Attendance\Models\MonthlySummary;
use App\Modules\People\Models\Enrolment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * April 2026 with no day counted, of a new enrolment unless given one.
 *
 * @extends Factory<MonthlySummary>
 */
class MonthlySummaryFactory extends Factory
{
    protected $model = MonthlySummary::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'enrolment_id' => Enrolment::factory(),
            'month' => '2026-04-01',
            'days_present' => 0,
            'days_absent' => 0,
            'days_leave' => 0,
            'days_left_early' => 0,
        ];
    }
}
