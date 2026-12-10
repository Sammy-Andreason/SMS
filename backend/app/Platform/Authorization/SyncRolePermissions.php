<?php

declare(strict_types=1);

namespace App\Platform\Authorization;

use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Tenancy\EverySchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Brings a later release's permissions into the school's roles, keeping every decision the school made (plan P8,
 * rulings R16, R19, R20, R21). Add-only: it never removes a row or sets one false that was true.
 *
 * A together set's decision for a role is read from the role's rows for the set's members as they stand before the
 * run (R21), not from whichever permission is first now, so a release that adds or reorders a set's members cannot
 * turn a set back on: any member recorded false means the set is off; members recorded, all true, means it is on;
 * no member recorded means the defaults decide.
 *
 * 1. Defaults, built-in roles only: each permission the registry grants the role and the school never decided (no
 *    row) is granted, or stored false when it is in a set that is off.
 * 2. Sets, every role, custom included: each member of a set that is on and has no row is granted, so a set is never
 *    held in part (R20).
 * 3. Rules, every role: what RoleRules::normalise() adds to what the role holds is granted, a missing row created or
 *    a false one set true: the locked keys on the built-in school admin, every staff role's and each derived key one
 *    of whose sources is held (R19). A member of a set that is off is never among them.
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
     * Every school, active or not (EverySchool: one transaction each; a failure rolls that school back, stops the run
     * and is let out naming the school, ruling R18).
     *
     * @return int how many schools gained a permission
     */
    public function syncEverySchool(): int
    {
        $changed = 0;

        EverySchool::each(function (School $school) use (&$changed): void {
            try {
                $granted = $this->syncCurrentSchool();
            } catch (Throwable $e) {
                throw new RuntimeException(__('console.school_failed', ['slug' => $school->slug, 'message' => $e->getMessage()]), previous: $e);
            }

            if ($granted !== []) {
                $changed++;
            }
        });

        return $changed;
    }

    /**
     * The current school, in one transaction (a savepoint inside EverySchool's), so its rows change together.
     *
     * @return list<array{role: string, permission: string}> what was granted, by role id
     */
    public function syncCurrentSchool(): array
    {
        return DB::transaction(function (): array {
            $this->builtIns->seed();
            $map = $this->registry->map();
            $granted = [];

            foreach (SchoolRole::query()->with('permissions')->orderBy('id')->get() as $role) {
                /** @var array<string, SchoolRolePermission> $rows */
                $rows = $role->permissions->keyBy('permission')->all();
                $grant = function (string $permission) use ($role, &$rows, &$granted): void {
                    if (isset($rows[$permission])) {
                        $rows[$permission]->update(['granted' => true]);
                    } else {
                        $rows[$permission] = $role->permissions()->create(['permission' => $permission, 'granted' => true]);
                    }
                    $granted[] = ['role' => $role->id, 'permission' => $permission];
                };

                [$on, $off] = $this->setDecisions($rows);

                if ($role->built_in !== null) {
                    foreach ($map[$role->built_in->value] ?? [] as $permission) {
                        if (isset($rows[$permission])) {
                            continue;
                        }
                        if (isset($off[$permission])) {
                            $rows[$permission] = $role->permissions()->create(['permission' => $permission, 'granted' => false]);
                        } else {
                            $grant($permission);
                        }
                    }
                }

                foreach (array_keys($on) as $permission) {
                    if (! isset($rows[$permission])) {
                        $grant($permission);
                    }
                }

                $held = array_keys(array_filter($rows, fn (SchoolRolePermission $row): bool => $row->granted));
                foreach (array_diff($this->rules->normalise($role, $held), $held) as $permission) {
                    if (! isset($off[$permission])) {
                        $grant($permission);
                    }
                }
            }

            if ($granted !== []) {
                $this->audit->record(self::AUDIT_ACTION, after: ['granted' => $granted]);
            }

            return $granted;
        });
    }

    /**
     * The members of each set that is on and of each set that is off for a role with these rows (R21): a set with a
     * member recorded false is off; with members recorded, all true, on; with none recorded, neither.
     *
     * @param  array<string, SchoolRolePermission>  $rows
     * @return array{0: array<string, true>, 1: array<string, true>}
     */
    private function setDecisions(array $rows): array
    {
        $on = [];
        $off = [];

        foreach ($this->rules->togetherSets() as $set) {
            $recorded = array_values(array_filter(array_map(fn (string $member): ?SchoolRolePermission => $rows[$member] ?? null, $set)));
            if ($recorded === []) {
                continue;
            }

            $held = array_filter($recorded, fn (SchoolRolePermission $row): bool => $row->granted) === $recorded;
            foreach ($set as $member) {
                if ($held) {
                    $on[$member] = true;
                } else {
                    $off[$member] = true;
                }
            }
        }

        return [$on, $off];
    }
}
