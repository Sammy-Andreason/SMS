<?php

declare(strict_types=1);

namespace App\Modules\People\Database\Factories;

use App\Modules\People\Models\Student;
use App\Modules\People\Models\StudentQuestionnaire;
use App\Modules\People\Questionnaires\Nps2027;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An empty response to the pilot's 2027 definition; creates the student in the current school unless given one.
 *
 * @extends Factory<StudentQuestionnaire>
 */
class StudentQuestionnaireFactory extends Factory
{
    protected $model = StudentQuestionnaire::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'student_id' => Student::factory(),
            'definition' => Nps2027::KEY,
            'answers' => [],
            'health_answers' => null,
        ];
    }
}
