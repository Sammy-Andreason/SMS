<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Platform\Settings\Models\SchoolSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Tests only: real settings are written by SaveSetting. The school's short name.
 *
 * @extends Factory<SchoolSetting>
 */
class SchoolSettingFactory extends Factory
{
    protected $model = SchoolSetting::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['key' => 'school.short_name', 'value' => 'Short name'];
    }
}
