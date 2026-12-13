<?php

declare(strict_types=1);

namespace App\Modules\Discipline\Database\Factories;

use App\Modules\Discipline\ActionTaken;
use App\Modules\Discipline\Category;
use App\Modules\Discipline\Models\DisciplineNote;
use App\Modules\Discipline\Severity;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A minor homework note of 4 May 2026 about a new student, by a new staff member.
 *
 * @extends Factory<DisciplineNote>
 */
class DisciplineNoteFactory extends Factory
{
    protected $model = DisciplineNote::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'student_id' => Student::factory(),
            'author_staff_id' => Staff::factory(),
            'day' => '2026-05-04',
            'category' => Category::Homework,
            'what_happened' => 'Did not bring the homework.',
            'action_taken' => ActionTaken::SpokenTo,
            'severity' => Severity::Minor,
        ];
    }
}
