<?php

declare(strict_types=1);

namespace App\Modules\School\Database\Factories;

use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Creates the year and class in the current school unless given them.
 *
 * @extends Factory<Section>
 */
class SectionFactory extends Factory
{
    protected $model = Section::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'academic_year_id' => AcademicYear::factory(),
            'class_id' => SchoolClass::factory(),
            'name' => 'A',
            'class_facilitator_staff_id' => null,
        ];
    }
}
