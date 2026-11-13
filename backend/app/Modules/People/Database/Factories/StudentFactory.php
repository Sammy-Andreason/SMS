<?php

declare(strict_types=1);

namespace App\Modules\People\Database\Factories;

use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Student>
 */
class StudentFactory extends Factory
{
    protected $model = Student::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'admission_no' => 'ADM-'.fake()->unique()->numerify('######'),
            'email' => null,
            'phone' => null,
            'login_enabled' => false,
            'status' => StudentStatus::Active,
        ];
    }
}
