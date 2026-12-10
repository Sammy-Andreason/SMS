<?php

declare(strict_types=1);

namespace App\Modules\People\Database\Factories;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolRoles;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Creates the staff member in the current school unless given one. A given `role` (a built-in Role or its key) picks
 * that built-in role of the current school; forRole() holds any of the school's roles.
 *
 * @extends Factory<StaffRole>
 */
class StaffRoleFactory extends Factory
{
    protected $model = StaffRole::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'staff_id' => Staff::factory(),
            'role' => Role::Facilitator,
            'role_id' => fn (array $attributes): string => app(SchoolRoles::class)->builtIn(self::roleOf($attributes['role'] ?? Role::Facilitator))->id,
        ];
    }

    /** Holds $role, built-in or the school's own. */
    public function forRole(SchoolRole $role): static
    {
        return $this->state(['role_id' => $role->id, 'role' => $role->built_in]);
    }

    private static function roleOf(mixed $role): Role
    {
        return $role instanceof Role ? $role : Role::from(is_string($role) ? $role : '');
    }
}
