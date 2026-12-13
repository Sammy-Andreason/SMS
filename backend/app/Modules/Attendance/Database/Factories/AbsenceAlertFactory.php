<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Attendance\Models\AbsenceAlert;
use App\Modules\People\Models\Enrolment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An alert sent now for 4 May 2026, of a new enrolment unless given one.
 *
 * @extends Factory<AbsenceAlert>
 */
class AbsenceAlertFactory extends Factory
{
    protected $model = AbsenceAlert::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['enrolment_id' => Enrolment::factory(), 'attendance_date' => '2026-05-04', 'sent_at' => now()];
    }
}
