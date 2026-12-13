<?php

declare(strict_types=1);

namespace App\Platform\Authorization;

use App\Platform\Approvals\Contracts\ApprovalQueue;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Modules\ModuleList;
use LogicException;

/**
 * What a school's staff role may be given, and what follows from a tick (plan P4, P6, P7): read from the modules'
 * `roleRules` and Platform's own (PermissionRegistry::ADMIN_KEEPS, ADMIN_ONLY, EVERY_STAFF_ROLE, NOT_OFFERED). A
 * singleton built from the ModuleList and the PermissionRegistry (AppServiceProvider), as the registry is.
 *
 * - Locked: the built-in school admin always keeps school.roles.manage and each module's `adminKeeps` (no lock-out).
 * - Admin only: school.roles.manage is offered on the built-in school admin alone.
 * - Every staff role: platform.files.download, platform.inbox.view and school.calendar.view, never a tick.
 * - Not offered: the parent and student apps' permissions.
 * - Together: a set ticked as one, shown as its first permission, which speaks for the set (ruling R16).
 * - Derived: never a tick, held exactly when one of its sources is: approvals.view from every registered approval
 *   queue's permission, and each module's `derived`. A derived key is never also tied, kept, on every staff role or
 *   never offered, and never derived from a derived key (refused when the rules are built).
 * - Money controls: [maker, approver] pairs one person should not hold together; the Roles screen warns.
 *
 * Applying the rules to today's defaults changes nothing (RoleRulesTest).
 */
final class RoleRules
{
    /** @var array<string, list<string>> group ('platform' or a module key, Platform first) => its permission keys */
    private array $groups = [];

    /** @var list<string> */
    private array $adminKeeps;

    /** @var array<string, list<string>> a set's first permission => the whole set */
    private array $together = [];

    /** @var array<string, string> each other member of a set (never a tick of its own) => the set's first permission */
    private array $tiedOff = [];

    /** @var array<string, list<string>> derived permission => its sources, Platform's approvals.view not yet included */
    private array $moduleDerived = [];

    /** @var array<string, list<string>>|null every derived permission => its sources (approvals.view resolved on first use) */
    private ?array $derived = null;

    /** @var list<array{maker: string, approver: string}> */
    private array $moneyPairs = [];

    /** @var array<string, string> permission key => label translation key, a together set's first key => the set's label */
    private array $labels;

    public function __construct(private readonly ModuleList $modules, PermissionRegistry $registry)
    {
        $this->groups['platform'] = array_keys(PermissionRegistry::PLATFORM_PERMISSIONS);
        $this->labels = $registry->permissions();
        $adminKeeps = PermissionRegistry::ADMIN_KEEPS;

        foreach ($modules->all as $manifest) {
            $this->groups[$manifest->key] = array_keys($manifest->permissions);
            $rules = $manifest->roleRules;
            $adminKeeps = [...$adminKeeps, ...$rules['adminKeeps']];

            foreach ($rules['together'] as $set) {
                foreach ($set['permissions'] as $permission) {
                    if (isset($this->tiedOff[$permission]) || isset($this->together[$permission])) {
                        throw new LogicException("Permission [{$permission}] is in two together sets.");
                    }
                }
                $first = $set['permissions'][0];
                $this->together[$first] = $set['permissions'];
                $this->labels[$first] = $set['labelKey'];
                foreach (array_slice($set['permissions'], 1) as $member) {
                    $this->tiedOff[$member] = $first;
                }
            }

            foreach ($rules['derived'] as $permission => $sources) {
                $this->moduleDerived[$permission] = $sources;
            }

            foreach ($rules['moneyControls'] as [$maker, $approver]) {
                $this->moneyPairs[] = ['maker' => $maker, 'approver' => $approver];
            }
        }

        foreach ($this->moduleDerived as $permission => $sources) {
            foreach ($sources as $source) {
                if (isset($this->moduleDerived[$source]) || $source === PermissionRegistry::APPROVALS_VIEW) {
                    throw new LogicException("Derived permission [{$permission}] follows [{$source}], itself derived.");
                }
            }
        }

        // A derived key is never a tick: one that is also tied, kept, on every staff role or never offered would make
        // offered() and normalise() disagree in silence.
        $fixed = array_flip([...array_keys($this->together), ...array_keys($this->tiedOff), ...$adminKeeps, ...PermissionRegistry::EVERY_STAFF_ROLE, ...PermissionRegistry::NOT_OFFERED]);
        foreach (array_keys($this->moduleDerived) as $permission) {
            if (isset($fixed[$permission])) {
                throw new LogicException("Derived permission [{$permission}] is also ticked together, kept by the school admin, on every staff role or never offered.");
            }
        }

        $known = $registry->permissions();
        foreach ($this->moneyPairs as $pair) {
            if (! isset($known[$pair['approver']])) {
                throw new LogicException("Money control [{$pair['maker']}, {$pair['approver']}] names an unknown permission.");
            }
        }

        // No duplicates to drop: a module's adminKeeps are its own permissions, and Platform's are Platform's.
        sort($adminKeeps);
        $this->adminKeeps = $adminKeeps;
    }

    /**
     * The ticks the form offers on $role, by group ('platform' first, then the modules in module order; a group with
     * none is left out). A together set is shown as its first permission. Derived, every-staff-role and not-offered
     * permissions are never ticks; school.roles.manage only on the built-in school admin.
     *
     * @return array<string, list<string>>
     */
    public function offered(SchoolRole $role): array
    {
        $derived = $this->derived();
        $hidden = array_flip([...PermissionRegistry::EVERY_STAFF_ROLE, ...PermissionRegistry::NOT_OFFERED, ...($this->isSchoolAdmin($role) ? [] : PermissionRegistry::ADMIN_ONLY)]);

        $offered = [];
        foreach ($this->groups as $group => $keys) {
            $ticks = array_values(array_filter($keys, fn (string $key): bool => ! isset($hidden[$key]) && ! isset($derived[$key]) && ! isset($this->tiedOff[$key])));
            if ($ticks !== []) {
                $offered[$group] = $ticks;
            }
        }

        return $offered;
    }

    /**
     * Every tick offered on $role, over every group, in offered() order.
     *
     * @return list<string>
     */
    public function offeredKeys(SchoolRole $role): array
    {
        return array_merge(...array_values($this->offered($role)));
    }

    /**
     * Every permission an offered tick on $role stands for (a together set, all its members), in offered() order: what
     * a save of the role decides, true or false (ruling R29). Derived, every-staff-role and not-offered keys are never
     * among them.
     *
     * @return list<string>
     */
    public function tickPermissions(SchoolRole $role): array
    {
        $permissions = [];
        foreach ($this->offeredKeys($role) as $tick) {
            $permissions = [...$permissions, ...$this->together[$tick] ?? [$tick]];
        }

        return $permissions;
    }

    /**
     * The ticks shown checked and fixed on $role: on the built-in school admin, school.roles.manage and each module's
     * `adminKeeps`, sorted; none elsewhere.
     *
     * @return list<string>
     */
    public function locked(SchoolRole $role): array
    {
        return $this->isSchoolAdmin($role) ? $this->adminKeeps : [];
    }

    /**
     * What is stored as granted for $role when $ticked is saved: the ticks it is offered (a key not offered is dropped;
     * SaveSchoolRole refuses it first), each together set expanded, the locked keys, every staff role's, then each
     * derived key exactly when one of its sources is held; sorted.
     *
     * @param  list<string>  $ticked
     * @return list<string>
     */
    public function normalise(SchoolRole $role, array $ticked): array
    {
        $offered = array_flip($this->offeredKeys($role));

        // Each a set of keys, keyed by the key itself.
        $granted = [];
        foreach ($ticked as $key) {
            if (isset($offered[$key])) {
                foreach ($this->together[$key] ?? [$key] as $permission) {
                    $granted[$permission] = $permission;
                }
            }
        }

        foreach ([...$this->locked($role), ...PermissionRegistry::EVERY_STAFF_ROLE] as $key) {
            $granted[$key] = $key;
        }

        // Last: a source may be a together member or a locked key.
        $derived = [];
        foreach ($this->derived() as $key => $sources) {
            if (array_intersect_key($granted, array_flip($sources)) !== []) {
                $derived[$key] = $key;
            }
        }

        // sort() makes the set a list.
        $keys = $granted + $derived;
        sort($keys);

        return $keys;
    }

    /**
     * $role's stored grants as the form's ticks: the offered keys it holds, a together set as its first key only when
     * all of it is held; sorted.
     *
     * @return list<string>
     */
    public function ticksOf(SchoolRole $role): array
    {
        $held = array_flip($role->grantedKeys());

        $ticks = [];
        foreach ($this->offeredKeys($role) as $key) {
            $needs = $this->together[$key] ?? [$key];
            if (array_diff_key(array_flip($needs), $held) === []) {
                $ticks[] = $key;
            }
        }
        sort($ticks);

        return $ticks;
    }

    /**
     * The translation key of $tick's label on the form: a together set's own label for its first key (the one tick
     * stands for the set), else the permission's label; the key itself for one no manifest declares.
     */
    public function labelKey(string $tick): string
    {
        return $this->labels[$tick] ?? $tick;
    }

    /**
     * Every together set, keyed by its first permission. The sync reads a role's decision for a set from its rows for
     * the set's members (ruling R21).
     *
     * @return array<string, list<string>>
     */
    public function togetherSets(): array
    {
        return $this->together;
    }

    /**
     * Every declared money control pair, in module order.
     *
     * @return list<array{maker: string, approver: string}>
     */
    public function moneyPairs(): array
    {
        return $this->moneyPairs;
    }

    /**
     * The money control pairs whose two permissions are both in $granted (normalised grants).
     *
     * @param  list<string>  $granted
     * @return list<array{maker: string, approver: string}>
     */
    public function moneyPairsHeld(array $granted): array
    {
        $held = array_flip($granted);

        return array_values(array_filter($this->moneyPairs, fn (array $pair): bool => isset($held[$pair['maker']], $held[$pair['approver']])));
    }

    private function isSchoolAdmin(SchoolRole $role): bool
    {
        return $role->built_in === Role::SchoolAdmin;
    }

    /**
     * Every derived permission with its sources: approvals.view from each registered approval queue's permission (read
     * once, on first use, as ApprovalQueues reads them), and each module's `derived`.
     *
     * @return array<string, list<string>>
     */
    private function derived(): array
    {
        if ($this->derived === null) {
            $queues = [];
            foreach ($this->modules->all as $manifest) {
                foreach ($manifest->approvals as $class) {
                    $queue = app($class);
                    $permission = $queue instanceof ApprovalQueue ? $queue->permission() : throw new LogicException("[{$class}] is no approval queue.");
                    $queues[] = isset($this->moduleDerived[$permission])
                        ? throw new LogicException("Approval queue permission [{$permission}] is itself derived.")
                        : $permission;
                }
            }

            // Two queues may share a permission: a source named twice changes nothing.
            $this->derived = [PermissionRegistry::APPROVALS_VIEW => $queues, ...$this->moduleDerived];
        }

        return $this->derived;
    }
}
