<?php

declare(strict_types=1);

namespace App\Modules\School\Database\Factories;

use App\Modules\School\Models\ClassSubject;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Subject;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Creates the class and subject in the current school unless given them.
 *
 * @extends Factory<ClassSubject>
 */
class ClassSubjectFactory extends Factory
{
    protected $model = ClassSubject::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['class_id' => SchoolClass::factory(), 'subject_id' => Subject::factory()];
    }
}
