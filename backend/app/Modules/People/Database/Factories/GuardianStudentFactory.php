<?php

declare(strict_types=1);

namespace App\Modules\People\Database\Factories;

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Creates the guardian and the student in the current school unless given them.
 *
 * @extends Factory<GuardianStudent>
 */
class GuardianStudentFactory extends Factory
{
    protected $model = GuardianStudent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'guardian_id' => Guardian::factory(),
            'student_id' => Student::factory(),
            'is_primary' => false,
        ];
    }
}
