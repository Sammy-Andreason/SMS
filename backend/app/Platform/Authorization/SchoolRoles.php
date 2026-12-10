<?php

declare(strict_types=1);

namespace App\Platform\Authorization;

use App\Platform\Authorization\Models\SchoolRole;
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
     * The built-in roles in Role::staff() order, then the school's own by name.
     *
     * @return Collection<int, SchoolRole>
     */
    public function all(): Collection
    {
        $order = array_flip(array_map(fn (Role $role): string => $role->value, Role::staff()));
        $rank = fn (SchoolRole $role): int => $role->built_in === null ? count($order) : $order[$role->built_in->value];

        return SchoolRole::query()->get()
            ->sort(fn (SchoolRole $a, SchoolRole $b): int => [$rank($a), mb_strtolower($a->name)] <=> [$rank($b), mb_strtolower($b->name)])
            ->values();
    }
}
