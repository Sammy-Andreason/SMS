<?php

declare(strict_types=1);

namespace App\Platform\Authorization;

use App\Platform\Identity\Models\User;
use App\Platform\Modules\ModuleList;
use Illuminate\Support\Facades\Gate;
use LogicException;

/**
 * Every permission and the role => permission map, built from the ModuleList plus the Platform's own
 * permissions. A singleton in the container (bound in AppServiceProvider from the ModuleList), so a test can
 * bind one with extra manifests to its own application only. Each permission is a Gate ability answered by
 * the request's AccessContext (defineGates).
 */
final class PermissionRegistry
{
    /** Switching modules on and off (ruling R2: a module's own setup permission switches it on the first time). */
    public const string SETTINGS_MODULES = 'settings.modules.manage';

    /** Money limits and schedules: approval limit, petty cash limits, reminder schedule, receipt format (§6.1). */
    public const string SETTINGS_MONEY = 'settings.money.manage';

    /** The school profile: short name and address. */
    public const string SETTINGS_SCHOOL = 'settings.school.manage';

    /**
     * Downloading a stored file through a signed link (FileStore::temporaryUrl). Every staff role and support hold
     * it: the real check is the permission of the screen that minted the link.
     */
    public const string FILES_DOWNLOAD = 'platform.files.download';

    /**
     * The in-app inbox (Stage 2 part 1): every staff role and support hold it, and so do parents and students (S51).
     * Each notice in it is already addressed to the reader, so the permission gates only the inbox itself.
     */
    public const string INBOX_VIEW = 'platform.inbox.view';

    /**
     * The school's home in the staff web (`/s/{school}`, its Home entry, the 403 page's link to it): every staff role,
     * a school's own included, and support hold it, never a tick (pilot browser test, Blocker 1). A role holding only
     * approvals (a director's) still lands on a home with a menu; parents and students never open the staff web.
     */
    public const string HOME_VIEW = 'platform.home.view';

    /**
     * The approvals inbox (plan M5, E5; Approvals\ApprovalQueues): held by exactly the roles that hold the permission of
     * a registered queue (every fee approve permission, payables.bill.approve and ledger.control.override are the
     * principal's, D33), as fees.reminder.schedule is granted to the holders of the permissions it stands for; a test
     * walks the real roles and queues (InboxTest). On a school's roles RoleRules derives it, never a tick.
     */
    public const string APPROVALS_VIEW = 'approvals.view';

    /**
     * Creating the school's staff roles and choosing what each may do. The built-in school admin's alone, locked on
     * there (ruling R4); support does not hold it.
     */
    public const string ROLES_MANAGE = 'school.roles.manage';

    /** Permissions the Platform itself owns: permission key => label translation key. */
    public const array PLATFORM_PERMISSIONS = [
        'platform.support.manage' => 'permission.platform.support.manage',
        self::SETTINGS_MODULES => 'permission.'.self::SETTINGS_MODULES,
        self::SETTINGS_MONEY => 'permission.'.self::SETTINGS_MONEY,
        self::SETTINGS_SCHOOL => 'permission.'.self::SETTINGS_SCHOOL,
        self::FILES_DOWNLOAD => 'permission.'.self::FILES_DOWNLOAD,
        self::HOME_VIEW => 'permission.'.self::HOME_VIEW,
        self::INBOX_VIEW => 'permission.'.self::INBOX_VIEW,
        self::APPROVALS_VIEW => 'permission.'.self::APPROVALS_VIEW,
        self::ROLES_MANAGE => 'permission.'.self::ROLES_MANAGE,
    ];

    /** Platform's own role rules (RoleRules; a module's are its manifest's `roleRules`). Locked on the built-in school admin. */
    public const array ADMIN_KEEPS = [self::ROLES_MANAGE];

    /** Offered on the built-in school admin only, on no other role. */
    public const array ADMIN_ONLY = [self::ROLES_MANAGE];

    /**
     * Held by every staff role, never a tick. school.calendar.view is School's, named as a string as NOT_OFFERED names
     * People's: the apps show the school calendar to every member of staff, a custom role's too (ruling S78). Checking
     * in and asking for leave are Leave's, likewise: a cook whose only role is a custom one does both (part 2 T37).
     */
    public const array EVERY_STAFF_ROLE = [self::FILES_DOWNLOAD, self::HOME_VIEW, self::INBOX_VIEW, 'school.calendar.view', 'staff.attendance.check_in', 'leave.request.create'];

    /**
     * Never offered on a staff role: the parent and student apps' (People's, Attendance's, Discipline's and Fees',
     * S50, P40), named as strings only, the way PLATFORM_GRANTS names roles. approvals.view is not offered either:
     * RoleRules derives it from every registered approval queue's permission.
     */
    public const array NOT_OFFERED = [
        'app.children.view', 'app.student.self',
        'child_leave.request', 'attendance.reports.view_child', 'attendance.reports.view_self',
        'discipline.note.view_child', 'discipline.note.view_self',
        'fees.child.view', 'fees.claim.create',
    ];

    /** @var array<string, list<string>> */
    public const array PLATFORM_GRANTS = [
        // approvals.view: the school admin decides leave (Stage 2 part 2 L5, N8).
        'school_admin' => ['platform.support.manage', self::SETTINGS_MODULES, self::SETTINGS_MONEY, self::SETTINGS_SCHOOL, self::FILES_DOWNLOAD, self::HOME_VIEW, self::INBOX_VIEW, self::ROLES_MANAGE, self::APPROVALS_VIEW],
        'principal' => [self::SETTINGS_MONEY, self::FILES_DOWNLOAD, self::HOME_VIEW, self::INBOX_VIEW, self::APPROVALS_VIEW],
        'accountant' => [self::FILES_DOWNLOAD, self::HOME_VIEW, self::INBOX_VIEW],
        'facilitator' => [self::FILES_DOWNLOAD, self::HOME_VIEW, self::INBOX_VIEW],
        'librarian' => [self::FILES_DOWNLOAD, self::HOME_VIEW, self::INBOX_VIEW],
        'support' => [self::FILES_DOWNLOAD, self::HOME_VIEW, self::INBOX_VIEW],
        'parent' => [self::INBOX_VIEW],
        'student' => [self::INBOX_VIEW],
    ];

    /** @var array<string, string> permission key => label translation key */
    private array $permissions = [];

    /** @var array<string, array<string, true>> role value => set of permission keys */
    private array $grants = [];

    public function __construct(ModuleList $modules)
    {
        $sources = [['platform', self::PLATFORM_PERMISSIONS, self::PLATFORM_GRANTS]];
        foreach ($modules->all as $manifest) {
            $sources[] = [$manifest->key, $manifest->permissions, $manifest->roleGrants];
        }

        foreach ($sources as [$owner, $permissions]) {
            foreach ($permissions as $key => $label) {
                if (isset($this->permissions[$key])) {
                    throw new LogicException("Permission [{$key}] is declared twice (again by [{$owner}]).");
                }
                $this->permissions[$key] = $label;
            }
        }

        foreach ($sources as [$owner, , $grants]) {
            foreach ($grants as $roleValue => $keys) {
                if (Role::tryFrom($roleValue) === null) {
                    throw new LogicException("[{$owner}] grants permissions to [{$roleValue}], which is not a role.");
                }
                foreach ($keys as $key) {
                    if (! isset($this->permissions[$key])) {
                        throw new LogicException("[{$owner}] grants [{$key}] to [{$roleValue}], but no manifest declares it.");
                    }
                    $this->grants[$roleValue][$key] = true;
                }
            }
        }
    }

    public function allows(Role $role, string $permission): bool
    {
        return isset($this->grants[$role->value][$permission]);
    }

    /**
     * @return array<string, string> permission key => label translation key
     */
    public function permissions(): array
    {
        return $this->permissions;
    }

    /**
     * Every role (in Role case order) with its permissions, sorted.
     *
     * @return array<string, list<string>> role value => permission keys
     */
    public function map(): array
    {
        $map = [];

        foreach (Role::cases() as $role) {
            $keys = array_keys($this->grants[$role->value] ?? []);
            sort($keys);
            $map[$role->value] = $keys;
        }

        return $map;
    }

    /**
     * Defines every permission as a Gate ability. It is allowed only while a school request has bound an
     * AccessContext (ResolveSchool) for that same user whose roles are granted it; otherwise it is denied.
     */
    public function defineGates(): void
    {
        foreach (array_keys($this->permissions) as $permission) {
            Gate::define($permission, static function (User $user) use ($permission): bool {
                $access = app()->bound(AccessContext::class) ? app(AccessContext::class) : null;

                // The context answers only for the user it was resolved for (Gate::forUser can ask about anyone).
                return $access instanceof AccessContext && $access->userId === $user->id && $access->can($permission);
            });
        }
    }
}
