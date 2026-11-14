<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Platform\Settings\Models\SchoolModule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Tests only: real switches are made by SwitchModule. A module switched on now.
 *
 * @extends Factory<SchoolModule>
 */
class SchoolModuleFactory extends Factory
{
    protected $model = SchoolModule::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['module_key' => 'module_'.fake()->unique()->lexify('????????'), 'enabled_at' => now()];
    }
}
