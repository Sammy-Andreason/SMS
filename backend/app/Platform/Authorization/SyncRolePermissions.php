<?php

declare(strict_types=1);

namespace App\Platform\Authorization;

use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Tenancy\EverySchool;

/**
 * Brings a later release's permissions into the school's roles, keeping every decision the school made (plan P8,
 * rulings R16, R19, R20). Add-only: it never removes a row or sets one false that was true.
 *
 * 1. Defaults, built-in roles only: each permission the registry grants the role and the school never decided (no
 *    row) is granted. A new member of a together set whose first permission the school took away is stored false
 *    instead: the first speaks for the set (R16).
 * 2. Rules, every role, custom included: what RoleRules::normalise() adds to what the role holds is granted, a
 *    missing row created or a false one set true. That is the locked keys on the built-in school admin, every staff
 *    role's, each derived key one of whose sources is held (R19), and the rest of each together set whose first
 *    permission is held, so a set is never held in part (R20).
 *
 * Writes through the models, so each row is audited, and records platform.school_role.permissions_synced once per
 * school that gained a permission. Safe to run again: a second run changes nothing.
 */
final readonly class SyncRolePermissions
{
    public const string AUDIT_ACTION = 'platform.school_role.permissions_synced';

    public function __construct(
        private BuiltInRoles $builtIns,
        private PermissionRegistry $registry,
        private RoleRules $rules,
        private AuditWriter $audit,
    ) {}

    /**
     * Every school, active or not (EverySchool: one transaction each; a failure stops the run, ruling R18).
     *
     * @return int how many schools gained a permission
     */
    public function syncEverySchool(): int
    {
        $changed = 0;

        EverySchool::each(function () use (&$changed): void {
            if ($this->syncCurrentSchool() !== []) {
                $changed++;
            }
        });

        return $changed;
    }

    /**
     * The current school. Call it inside a transaction (EverySchool gives one), so the school's rows change together.
     *
     * @return list<array{role: string, permission: string}> what was granted, by role id
     */
    public function syncCurrentSchool(): array
    {
        $this->builtIns->seed();
        $map = $this->registry->map();
        $granted = [];

        foreach (SchoolRole::query()->with('permissions')->orderBy('id')->get() as $role) {
            /** @var array<string, SchoolRolePermission> $rows */
            $rows = $role->permissions->keyBy('permission')->all();

            if ($role->built_in !== null) {
                foreach ($map[$role->built_in->value] ?? [] as $permission) {
                    if (isset($rows[$permission])) {
                        continue;
                    }

                    $first = $this->rules->firstOfSet($permission);
                    $value = ! ($first !== null && $first !== $permission && isset($rows[$first]) && ! $rows[$first]->granted);
                    $rows[$permission] = $role->permissions()->create(['permission' => $permission, 'granted' => $value]);
                    if ($value) {
                        $granted[] = ['role' => $role->id, 'permission' => $permission];
                    }
                }
            }

            $held = array_keys(array_filter($rows, fn (SchoolRolePermission $row): bool => $row->granted));
            foreach (array_diff($this->rules->normalise($role, $held), $held) as $permission) {
                if (isset($rows[$permission])) {
                    $rows[$permission]->update(['granted' => true]);
                } else {
                    $role->permissions()->create(['permission' => $permission, 'granted' => true]);
                }
                $granted[] = ['role' => $role->id, 'permission' => $permission];
            }
        }

        if ($granted !== []) {
            $this->audit->record(self::AUDIT_ACTION, after: ['granted' => $granted]);
        }

        return $granted;
    }
}
