<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Role;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Tests only: real built-in roles are made by BuiltInRoles. A custom role (built_in null) with a unique name, in the
 * current school.
 *
 * @extends Factory<SchoolRole>
 */
class SchoolRoleFactory extends Factory
{
    protected $model = SchoolRole::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['name' => 'Role '.fake()->unique()->lexify('????????'), 'description' => null, 'built_in' => null];
    }

    /** One of the built-in roles, named after its key. */
    public function builtIn(Role $role): static
    {
        return $this->state(['name' => 'Built-in '.$role->value, 'built_in' => $role]);
    }
}
