<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Fees\Livewire\Refunds\DepositReleases;
use App\Modules\Payables\Livewire\Approvals\Bills as BillApprovals;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\RoleRules;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Navigation;
use App\Platform\Ui\NavItem;
use App\Platform\Ui\Table\RowAction;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Livewire\Component;
use LogicException;
use ReflectionMethod;

/**
 * The school web's Livewire screens and the permissions that guard them: each screen's route permission, a kit
 * table's row actions, and the roles that hold one permission without another.
 */
final class ScreenPermissions
{
    /**
     * The route names of the nav entries $user sees in $school, in the nav's order.
     *
     * @return list<string>
     */
    public static function navRoutes(School $school, User $user): array
    {
        return app(CurrentSchool::class)->run($school, fn (): array => array_map(fn (NavItem $item): string => $item->route, app(Navigation::class)->for(app(SchoolAccess::class)->resolve($user, $school))));
    }

    /**
     * The setup permissions whose screens, lists included, open to their holders only (Fees setup, design 7.1; the
     * Fees approvals screens, plan N5, C10a, C10b and pilot plan B2.4b, whose decisions are their route's permission; the refunds list,
     * C10b, the accountant's alone, whose Mark paid and Void are its route's permission; the deposit releases list, pilot
     * plan B2.6, the accountant's (and the principal's on their own route), whose Mark paid and Void are fees.deposit.record;
     * the concessions list, whose End is
     * the proposer's own permission; the manual journal approvals, L3, the principal's; the bills, E2a, the accountant's, and their approvals the
     * principal's; the budget approvals, G3, the principal's; the website screens, which only their editors open, website
     * plan N22; the leave types, Stage 2 part 2 L1, whose Archive and Restore are the route's leave.types.manage): a
     * row action there may need the route's own permission (ScreenPermissionsTest). Pinned: a permission joins this
     * list only for a screen no viewer should open.
     */
    public const array SETUP_SCREEN_PERMISSIONS = ['fees.setup.manage', 'fees.concession.approve', 'fees.cancellation.approve', 'fees.refund.approve', 'fees.deposit.approve', 'fees.deposit.record', 'fees.refund.request', 'fees.concession.manage', 'fees.charge.adjust', 'ledger.control.override', 'payables.supplier.manage', 'payables.bill.manage', 'payables.bill.approve', 'ledger.budget.approve', 'school.roles.manage', 'website.manage', 'leave.types.manage'];

    /**
     * The screens on routes of more than one permission, each with exactly those permissions, its own first (pilot plan
     * B1.3, B2.6): the bill approvals page lists and decides the standard tier on `payables.approvals` and, told its tier by
     * the route's default, the bills above the principal's limit on `payables.approvals.high`. Its own permission is the
     * one a mount with no route default reads (the walks mount it so); every route is probed with its own permission.
     * Pinned: any other screen on routes of different permissions is refused, as before.
     *
     * @var array<class-string<Component>, list<string>>
     */
    public const array MULTI_ROUTE_SCREENS = [
        BillApprovals::class => ['payables.bill.approve', 'payables.bill.approve_high'],
        // The deposit releases (pilot plan B2.6, ruling R132): the accountant's list on fees.refunds.deposits, and the
        // same list on fees.approvals.deposits.all for the principal, who voids a release decided or paid on an earlier day.
        DepositReleases::class => ['fees.deposit.record', 'fees.deposit.approve'],
    ];

    /**
     * The probeable web school routes that render $component.
     *
     * @param  class-string<Component>  $component
     * @return list<Route>
     */
    public static function routesOf(string $component): array
    {
        return array_values(array_filter(
            RouteWalker::probeableRoutes(),
            fn (Route $route): bool => RouteWalker::isWeb($route) && $route->getAction('livewire_component') === $component,
        ));
    }

    /**
     * The owner area's routes that render $component (RouteWalker::isOwner).
     *
     * @param  class-string<Component>  $component
     * @return list<Route>
     */
    public static function ownerRoutesOf(string $component): array
    {
        return array_values(array_filter(
            RouteFacade::getRoutes()->getRoutes(),
            fn (Route $route): bool => RouteWalker::isOwner($route) && $route->getAction('livewire_component') === $component,
        ));
    }

    /**
     * The screens of one area: those with a school web route ($owner false) or an owner route ($owner true).
     *
     * @param  list<class-string<Component>>  $components
     * @return list<class-string<Component>>
     */
    public static function screensOf(array $components, bool $owner): array
    {
        return array_values(array_filter(
            $components,
            fn (string $class): bool => ($owner ? self::ownerRoutesOf($class) : self::routesOf($class)) !== [],
        ));
    }

    /**
     * The components that write or act (a kit table, or a public save()) but are on no school route and no owner
     * route: a screen neither walk would check.
     *
     * @param  list<class-string<Component>>  $components
     * @return list<class-string<Component>>
     */
    public static function unroutedScreens(array $components): array
    {
        return array_values(array_filter(
            $components,
            fn (string $class): bool => (in_array(KitTables::components([$class])[0] ?? null, [$class], true)
                || (method_exists($class, 'save') && (new ReflectionMethod($class, 'save'))->isPublic()))
                && self::routesOf($class) === [] && self::ownerRoutesOf($class) === [],
        ));
    }

    /**
     * The one permission every route of the screen declares.
     *
     * @param  class-string<Component>  $component
     */
    public static function routePermission(string $component): string
    {
        $permissions = array_values(array_unique(array_map(
            fn (Route $route): string => RouteWalker::permissionOf($route) ?? '',
            self::routesOf($component),
        )));

        if (count($permissions) === 1 && $permissions[0] !== '') {
            return $permissions[0];
        }
        $pinned = self::MULTI_ROUTE_SCREENS[$component] ?? null;
        if ($pinned !== null) {
            $sorted = $pinned;
            sort($sorted);
            sort($permissions);
            if ($sorted === $permissions) {
                return $pinned[0];
            }
        }

        throw new LogicException("[{$component}] has no route, or routes with different permissions.");
    }

    /**
     * The screens with a public save(): the forms.
     *
     * @param  list<class-string<Component>>  $components
     * @return list<class-string<Component>>
     */
    public static function forms(array $components): array
    {
        return array_values(array_filter(
            $components,
            fn (string $class): bool => self::submits($class) !== [] && self::routesOf($class) !== [],
        ));
    }

    /**
     * The methods a form screen writes through: its public `save()`, or the ones it lists in a `SUBMITS` constant
     * (a screen whose writes have other names, such as Check and Import on the statement import, F2 fix round 1).
     *
     * @param  class-string  $class
     * @return list<string>
     */
    public static function submits(string $class): array
    {
        $listed = defined($class.'::SUBMITS') ? constant($class.'::SUBMITS') : null;
        if (is_array($listed)) {
            return array_values(array_filter($listed, 'is_string'));
        }

        return method_exists($class, 'save') && (new ReflectionMethod($class, 'save'))->isPublic() ? ['save'] : [];
    }

    /**
     * A kit table's declared row actions. Needs a current school (a screen may read its state to build them).
     *
     * @param  class-string<Component>  $component
     * @return list<RowAction>
     */
    public static function rowActions(string $component): array
    {
        $actions = (new ReflectionMethod($component, 'rowActions'))->invoke(new $component);

        if (! is_array($actions)) {
            throw new LogicException("[{$component}] is not a kit table.");
        }

        return array_values(array_filter($actions, fn (mixed $action): bool => $action instanceof RowAction));
    }

    /**
     * Each row action's label and confirm keys missing from lang/en.json, as "name: [key]". RowAction::archivePair
     * builds its keys, so the translation guard, which reads literals, cannot see them; this reads the built ones.
     *
     * @param  array<string, RowAction>  $actions  name => action
     * @return list<string>
     */
    public static function untranslatedKeys(array $actions): array
    {
        /** @var array<string, string> $lang */
        $lang = json_decode((string) file_get_contents(base_path('lang/en.json')), true, flags: JSON_THROW_ON_ERROR);
        $problems = [];

        foreach ($actions as $name => $action) {
            foreach (array_filter([$action->labelKey, $action->confirmKey()]) as $key) {
                if (! array_key_exists($key, $lang)) {
                    $problems[] = "{$name}: [{$key}]";
                }
            }
        }

        return $problems;
    }

    /**
     * The role a walk signs in as to pass $permission: the school admin when granted it, else the first staff role
     * that is (Books setup is the accountant's, not the school admin's), else parent or student for the family apps'
     * own routes (app.children.view, app.student.self), which no staff role may hold.
     */
    public static function roleWith(string $permission): Role
    {
        return self::roleWithOrNull($permission) ?? throw new LogicException("No role holds [{$permission}].");
    }

    /** roleWith(), or null when no built-in role is granted $permission. */
    public static function roleWithOrNull(string $permission): ?Role
    {
        $registry = app(PermissionRegistry::class);

        foreach ([Role::SchoolAdmin, ...Role::staff(), Role::Parent, Role::Student] as $role) {
            if ($registry->allows($role, $permission)) {
                return $role;
            }
        }

        return null;
    }

    /**
     * A user of $school who holds $permission, for a walk's positive control: of the built-in role that holds it
     * (roleWith), else, for a permission no built-in role grants but a school may tick on a role of its own
     * (RoleRules::offeredKeys; payables.bill.approve_high, pilot plan B1.3), a staff member whose custom role holds
     * exactly it. A permission neither holds is refused, as roleWith() refuses it.
     */
    public static function holderOf(School $school, string $permission): User
    {
        $role = self::roleWithOrNull($permission);
        if ($role !== null) {
            return ActsInSchool::userWithRole($school, $role);
        }
        if (! in_array($permission, app(RoleRules::class)->offeredKeys(new SchoolRole), true)) {
            throw new LogicException("No role holds [{$permission}].");
        }

        return ActsInSchool::userWithCustomRole($school, [$permission], 'Holder of '.$permission);
    }

    /** What holderOf() makes a user as, to make one per school: the built-in role's key, or the permission. */
    public static function holderKey(string $permission): string
    {
        return self::roleWithOrNull($permission)->value ?? 'custom '.$permission;
    }

    /**
     * The staff roles granted $has but not $lacks ($has null: any staff role without $lacks).
     *
     * @return list<Role>
     */
    public static function rolesWithout(string $lacks, ?string $has = null): array
    {
        $registry = app(PermissionRegistry::class);

        return array_values(array_filter(
            Role::staff(),
            fn (Role $role): bool => ! $registry->allows($role, $lacks) && ($has === null || $registry->allows($role, $has)),
        ));
    }
}
