<?php

declare(strict_types=1);

namespace App\Platform\Authorization;

use App\Platform\Authorization\Models\SchoolRole;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use LogicException;

/**
 * The current school's roles (row-level security scopes every read to it).
 */
final class SchoolRoles
{
    /** The school's built-in $role. Every school has all five (BuiltInRoles), so a missing one is a bug. */
    public function builtIn(Role $role): SchoolRole
    {
        return SchoolRole::query()->where('built_in', $role->value)->first()
            ?? throw new LogicException("The current school has no built-in [{$role->value}] role.");
    }

    /**
     * What the roles $roleIds give, in one query: the built-in Role of each built-in one (in Role case order; one
     * with no granted permission still counts) and the permissions granted to any of them (sorted, unique). An id
     * that is not a role of the current school gives nothing. Read fresh on every call: nothing is cached.
     *
     * @param  list<string>  $roleIds
     * @return array{builtIns: list<Role>, permissions: list<string>}
     */
    public function grantsOf(array $roleIds): array
    {
        if ($roleIds === []) {
            return ['builtIns' => [], 'permissions' => []];
        }

        $rows = SchoolRole::query()
            ->leftJoin('school_role_permissions', function (JoinClause $join): void {
                $join->on('school_role_permissions.role_id', '=', 'school_roles.id')->where('school_role_permissions.granted', true);
            })
            ->whereIn('school_roles.id', $roleIds)
            ->toBase()
            ->get(['school_roles.built_in', 'school_role_permissions.permission']);

        $held = [];
        $permissions = [];
        foreach ($rows as $row) {
            $builtIn = isset($row->built_in) && is_string($row->built_in) ? Role::tryFrom($row->built_in) : null;
            if ($builtIn !== null) {
                $held[$builtIn->value] = true;
            }
            if (isset($row->permission) && is_string($row->permission)) {
                $permissions[$row->permission] = true;
            }
        }

        $permissions = array_keys($permissions);
        sort($permissions);

        return [
            'builtIns' => array_values(array_filter(Role::cases(), fn (Role $role): bool => isset($held[$role->value]))),
            'permissions' => $permissions,
        ];
    }

    /**
     * The school's names of the roles $roleIds, in all()'s order. An id that is not a role of the current school
     * gives nothing.
     *
     * @param  list<string>  $roleIds
     * @return list<string>
     */
    public function namesOf(array $roleIds): array
    {
        if ($roleIds === []) {
            return [];
        }

        return array_values(SchoolRole::query()->whereIn('id', $roleIds)->get()->sort(self::compare(...))
            ->map(fn (SchoolRole $role): string => $role->name)->all());
    }

    /**
     * The built-in roles in Role::staff() order, then the school's own by name.
     *
     * @return Collection<int, SchoolRole>
     */
    public function all(): Collection
    {
        return SchoolRole::query()->get()->sort(self::compare(...))->values();
    }

    /** The order of all(): built-in roles in Role::staff() order, then the school's own by name, whatever its case. */
    public static function compare(SchoolRole $a, SchoolRole $b): int
    {
        $order = array_flip(array_map(fn (Role $role): string => $role->value, Role::staff()));
        $rank = fn (SchoolRole $role): int => $role->built_in === null ? count($order) : $order[$role->built_in->value];

        return [$rank($a), mb_strtolower($a->name)] <=> [$rank($b), mb_strtolower($b->name)];
    }
}
