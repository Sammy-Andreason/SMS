<?php

declare(strict_types=1);

namespace App\Modules\People\Database\Factories;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Role;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Creates the staff member in the current school unless given one.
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
        ];
    }
}
