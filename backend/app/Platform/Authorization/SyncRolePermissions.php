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
 * 1. Defaults, built-in roles only: each permission the registry grants the role that a tick stands for and the school
 *    never decided (no row) is granted, or stored false when it is in a set that is off. A derived key is left to step
 *    3, so it arrives only with one of its sources (phase review M2).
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

            foreach (SchoolRole::query()->orderBy('id')->pluck('id') as $id) {
                // Locked as SaveSchoolRole locks it, then its rows read: a save of the role running now is waited for
                // and read, never raced to the same row (phase review M1). A role deleted meanwhile is skipped.
                $role = SchoolRole::query()->whereKey($id)->lock('for no key update')->first();
                if ($role === null) {
                    continue;
                }
                /** @var array<string, SchoolRolePermission> $rows */
                $rows = $role->permissions()->get()->keyBy('permission')->all();
                $grant = function (string $permission) use ($role, &$rows, &$granted): void {
                    if (isset($rows[$permission])) {
                        $rows[$permission]->update(['granted' => true]);
                    } else {
                        $rows[$permission] = $role->permissions()->create(['permission' => $permission, 'granted' => true]);
                    }
                    $granted[] = ['role' => $role->id, 'permission' => $permission];
                };

                $sets = $this->setDecisions($rows);

                if ($role->built_in !== null) {
                    // Only what a tick stands for: a derived, every-staff-role or locked key follows from step 3.
                    $decidable = array_flip($this->rules->tickPermissions($role));
                    foreach ($map[$role->built_in->value] ?? [] as $permission) {
                        if (isset($rows[$permission]) || ! isset($decidable[$permission])) {
                            continue;
                        }
                        if (($sets[$permission] ?? null) === false) {
                            $rows[$permission] = $role->permissions()->create(['permission' => $permission, 'granted' => false]);
                        } else {
                            $grant($permission);
                        }
                    }
                }

                foreach (array_keys(array_filter($sets)) as $permission) {
                    if (! isset($rows[$permission])) {
                        $grant($permission);
                    }
                }

                $held = array_keys(array_filter($rows, fn (SchoolRolePermission $row): bool => $row->granted));
                foreach (array_diff($this->rules->normalise($role, $held), $held) as $permission) {
                    if (($sets[$permission] ?? null) !== false) {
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
     * Each member of a set the role decided, with whether the set is on, for a role with these rows (R21): a set with a
     * member recorded false is off; with members recorded, all true, on. A set with none recorded is left out.
     *
     * @param  array<string, SchoolRolePermission>  $rows
     * @return array<string, bool> member => whether its set is on
     */
    private function setDecisions(array $rows): array
    {
        $decisions = [];

        foreach ($this->rules->togetherSets() as $set) {
            $recorded = array_filter(array_map(fn (string $member): ?SchoolRolePermission => $rows[$member] ?? null, $set));
            if ($recorded !== []) {
                $on = array_all($recorded, fn (SchoolRolePermission $row): bool => $row->granted);
                $decisions += array_fill_keys($set, $on);
            }
        }

        return $decisions;
    }
}
