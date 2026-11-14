<?php

declare(strict_types=1);

namespace App\Modules\People\Database\Factories;

use App\Modules\People\Models\Student;
use App\Modules\People\Models\StudentEmergencyContact;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Creates the student in the current school unless given one.
 *
 * @extends Factory<StudentEmergencyContact>
 */
class StudentEmergencyContactFactory extends Factory
{
    protected $model = StudentEmergencyContact::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'student_id' => Student::factory(),
            'name' => fake()->name(),
            'relationship' => 'aunt',
            'phone' => '+97577'.fake()->numerify('######'),
        ];
    }
}
