<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\PermissionRegistry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Tests only. A granted permission on a new custom role in the current school unless given one.
 *
 * @extends Factory<SchoolRolePermission>
 */
class SchoolRolePermissionFactory extends Factory
{
    protected $model = SchoolRolePermission::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['role_id' => SchoolRole::factory(), 'permission' => PermissionRegistry::FILES_DOWNLOAD, 'granted' => true];
    }
}
