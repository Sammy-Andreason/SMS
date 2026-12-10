<?php

declare(strict_types=1);

namespace App\Platform\Authorization;

use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\EverySchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Gives a school the five built-in staff roles, each holding today's registry grants. A role the school already has
 * is left exactly as it is (its name, its permissions, its false rows): only missing built-ins are inserted, so it
 * is safe to run again. Bulk inserts, so no audit rows: the defaults are not a person's change, and CreateSchool
 * already records `owner.school.created`.
 */
final readonly class BuiltInRoles
{
    public function __construct(private CurrentSchool $current, private PermissionRegistry $registry) {}

    /** Seeds the current school's missing built-in roles. */
    public function seed(): void
    {
        $this->seedCurrent();
    }

    /**
     * Seeds $school: directly when it is the current school (CreateSchool saves it there, inside its transaction),
     * else as that school (CurrentSchool::run refuses inside a transaction: a programming error, left loud).
     */
    public function seedFor(School $school): void
    {
        if ($this->current->id() === $school->id) {
            $this->seedCurrent();

            return;
        }

        $this->current->run($school, fn (): int => $this->seedCurrent());
    }

    /**
     * Every school, active or not (the migration that brought roles in, and any later repair).
     *
     * @return int how many schools gained roles
     */
    public function seedEverySchool(): int
    {
        $gained = 0;

        EverySchool::each(function () use (&$gained): void {
            if ($this->seedCurrent() > 0) {
                $gained++;
            }
        });

        return $gained;
    }

    /** @return int how many roles it inserted */
    private function seedCurrent(): int
    {
        $school = $this->current->require();

        return DB::transaction(function () use ($school): int {
            $have = SchoolRole::query()->whereNotNull('built_in')->get(['built_in'])->map(fn (SchoolRole $role): ?string => $role->built_in?->value)->all();
            $map = $this->registry->map();
            $now = now();
            $roles = [];
            $grants = [];

            foreach (Role::staff() as $role) {
                if (in_array($role->value, $have, true)) {
                    continue;
                }

                $roleId = (string) Str::uuid7();
                $roles[] = [
                    'id' => $roleId, 'school_id' => $school->id, 'name' => __('role.'.$role->value), 'description' => null,
                    'built_in' => $role->value, 'created_at' => $now, 'updated_at' => $now,
                ];

                foreach ($map[$role->value] as $permission) {
                    $grants[] = [
                        'id' => (string) Str::uuid7(), 'school_id' => $school->id, 'role_id' => $roleId,
                        'permission' => $permission, 'granted' => true, 'created_at' => $now, 'updated_at' => $now,
                    ];
                }
            }

            if ($roles !== []) {
                SchoolRole::query()->insert($roles);
            }

            if ($grants !== []) {
                SchoolRolePermission::query()->insert($grants);
            }

            return count($roles);
        });
    }
}
