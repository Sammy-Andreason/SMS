<?php

declare(strict_types=1);

namespace App\Modules\People\Database\Factories;

use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\School\Models\Section;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Creates the enrolment in the current school unless given one, and a section of the enrolment's own year and
 * class unless given one. Open from the day the student joined.
 *
 * @extends Factory<EnrolmentPlacement>
 */
class EnrolmentPlacementFactory extends Factory
{
    protected $model = EnrolmentPlacement::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'enrolment_id' => Enrolment::factory(),
            'section_id' => fn (array $attributes): string => Section::factory()->create([
                'academic_year_id' => self::enrolment($attributes)->academic_year_id,
                'class_id' => self::enrolment($attributes)->class_id,
            ])->id,
            'starts_on' => fn (array $attributes): string => self::enrolment($attributes)->joined_on->toDateString(),
            'ends_on' => null,
        ];
    }

    /**
     * @param  array<mixed>  $attributes  the attributes made so far
     */
    private static function enrolment(array $attributes): Enrolment
    {
        $id = $attributes['enrolment_id'] ?? null;

        return Enrolment::query()->findOrFail(is_string($id) ? $id : '');
    }
}
