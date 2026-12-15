<?php

declare(strict_types=1);

namespace App\Platform\Modules;

use App\Platform\Approvals\Contracts\ApprovalQueue;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Notifications\Channel;
use App\Platform\Reporting\Contracts\Report;
use App\Platform\Settings\Contracts\SettingGuard;
use App\Platform\Settings\SettingDefinition;
use App\Platform\Ui\Contracts\HomeCard;
use App\Platform\Ui\Contracts\PartyLabel;
use App\Platform\Ui\Contracts\SourceLink;
use InvalidArgumentException;

/**
 * What a module declares about itself in its `module.php`.
 *
 * The platform never imports from `Modules\`: the provider is carried here as a
 * class-name string and only resolved by the container.
 *
 * `studentLinks` are the module's pages about one student (route parameter `student`), which People's student page
 * links while the module is on and the viewer holds the entry's permission, one of the module's own.
 *
 * `sourceLinks` say which of the module's pages shows the document a journal was posted from (Ui\SourceLinks, plan
 * M1): the journals screen links it while the module is on. `partyLabels` name the parties of a kind the module
 * owns (a student, a supplier) for the ledger's screens (Ui\PartyLabels). `settingsLinks` are the module's own
 * screens for money settings that need more checks than a setting's rules (Fees' reminder schedule): the Money settings
 * page links them (Settings\SettingsLinks), each a route of the module's own (its name starts with "{key}.").
 * `approvals` are the module's queues of documents waiting for a decision, which the approvals inbox lists and the
 * shell counts (Approvals\ApprovalQueues, plan M5). `bankLineLinks` are the module's forms that record from a bank
 * statement line what the books are missing (plan M4: Fees' Record payment for money in, Payables' Pay bills for money
 * out), which Banking's Reconcile screen offers on an unmatched line: each a route of the module's own (its name starts
 * with "{key}."), a label key, a permission of its own and the line's direction (`in` or `out`); the form reads the
 * line's `amount`, `date`, `reference` and `account` from its query as starting values.
 *
 * `roleRules` are the module's rules for the Roles screen (Authorization\RoleRules): `adminKeeps`, its permissions the
 * built-in school admin always holds (locked ticks, no lock-out); `together`, sets of its permissions ticked as one
 * (the first speaks for the set, ruling R16), each with a label key; `derived`, its permissions that are never ticked
 * but held exactly when one of their sources is (a source may be a Platform permission); `moneyControls`, pairs
 * [maker, approver] one person should not hold together (the warning): the maker its own, the approver its own or a
 * Platform one.
 *
 * `settingGuards` are the module's checks of its settings taken together (Settings\Contracts\SettingGuard, pilot plan
 * N2), which SaveSetting::many() calls under the settings lock whenever a save changes one of the module's settings.
 *
 * `switch` is null for a module that is always on (every core module, and a feature module that declares none); a
 * switchable feature module declares one (ModuleSwitch). `path` is the module's directory (where its `module.php`,
 * `Routes/` and `Database/Migrations` are).
 */
final readonly class ModuleManifest
{
    public const string TIER_CORE = 'core';

    public const string TIER_FEATURE = 'feature';

    /** A module that declares no role rules. */
    public const array NO_ROLE_RULES = ['adminKeeps' => [], 'together' => [], 'derived' => [], 'moneyControls' => []];

    /**
     * @param  'core'|'feature'  $tier
     * @param  list<string>  $dependsOn  keys of the modules this one needs
     * @param  array<string, string>  $permissions  permission key => label translation key
     * @param  array<string, list<string>>  $roleGrants  role value => permission keys
     * @param  list<array<string, mixed>>  $nav
     * @param  class-string  $provider  the module's service provider
     * @param  array<string, SettingDefinition>  $settings  setting key => definition; each key starts with "{key}."
     * @param  array<string, array{channels: list<'sms'|'email'|'inbox'|'push'>}>  $notifications  notification type ("{key}.<name>") => its channels, in order
     * @param  list<class-string<Report>>  $reports  the module's exportable reports (ReportRegistry)
     * @param  list<array{route: string, labelKey: string, permission: string}>  $studentLinks  pages about one student (Ui\StudentLinks)
     * @param  list<class-string<HomeCard>>  $homeCards  the module's cards on the school's home (Ui\HomeCards)
     * @param  list<class-string<SourceLink>>  $sourceLinks  the module's pages for a journal's source document (Ui\SourceLinks)
     * @param  list<class-string<PartyLabel>>  $partyLabels  the module's names for a control account's parties (Ui\PartyLabels)
     * @param  list<array{route: string, labelKey: string}>  $settingsLinks  the module's own money settings screens (Settings\SettingsLinks)
     * @param  list<class-string<ApprovalQueue>>  $approvals  the module's kinds of document waiting for a decision (Approvals\ApprovalQueues)
     * @param  list<array{route: string, labelKey: string, permission: string, direction: 'in'|'out'}>  $bankLineLinks  the module's forms filled from a bank line
     * @param  array{adminKeeps: list<string>, together: list<array{permissions: list<string>, labelKey: string}>, derived: array<string, list<string>>, moneyControls: list<array{0: string, 1: string}>}  $roleRules  the module's rules for the Roles screen (Authorization\RoleRules)
     * @param  list<class-string<SettingGuard>>  $settingGuards  the module's checks of its settings taken together (SaveSetting)
     */
    public function __construct(
        public string $key,
        public string $tier,
        public array $dependsOn,
        public array $permissions,
        public array $roleGrants,
        public array $nav,
        public string $provider,
        public array $settings = [],
        public ?ModuleSwitch $switch = null,
        public string $path = '',
        public array $notifications = [],
        public array $reports = [],
        public array $studentLinks = [],
        public array $homeCards = [],
        public array $sourceLinks = [],
        public array $partyLabels = [],
        public array $settingsLinks = [],
        public array $approvals = [],
        public array $bankLineLinks = [],
        public array $roleRules = self::NO_ROLE_RULES,
        public array $settingGuards = [],
    ) {}

    /** Whether a school switches this module on and off (school_modules); otherwise it is always on. */
    public function isSwitchable(): bool
    {
        return $this->switch !== null;
    }

    /**
     * @param  array<array-key, mixed>  $data  the array returned by a `module.php`
     * @param  string  $path  the module's directory
     */
    public static function fromArray(array $data, string $path = ''): self
    {
        $key = $data['key'] ?? null;
        $tier = $data['tier'] ?? null;
        $provider = $data['provider'] ?? null;

        if (! is_string($key) || $key === '') {
            throw new InvalidArgumentException('Module manifest needs a non-empty string "key".');
        }

        if ($tier !== self::TIER_CORE && $tier !== self::TIER_FEATURE) {
            throw new InvalidArgumentException("Module [{$key}] tier must be 'core' or 'feature'.");
        }

        if (! is_string($provider) || ! class_exists($provider)) {
            throw new InvalidArgumentException("Module [{$key}] needs a \"provider\" class.");
        }

        $permissions = self::stringMap($data['permissions'] ?? [], $key, 'permissions');
        $switch = $data['switch'] ?? null;
        if ($switch !== null && ! is_array($switch)) {
            throw new InvalidArgumentException("Module [{$key}] switch must be null or a map.");
        }
        $switch = $switch === null ? null : ModuleSwitch::fromArray($switch, $key, $permissions);

        if ($switch !== null && $tier === self::TIER_CORE) {
            throw new InvalidArgumentException("Module [{$key}] is core, so always on: it cannot declare a switch.");
        }

        return new self(
            key: $key,
            tier: $tier,
            dependsOn: self::stringList($data['dependsOn'] ?? [], $key, 'dependsOn'),
            permissions: $permissions,
            roleGrants: self::roleGrants($data['roleGrants'] ?? [], $key),
            nav: self::navList($data['nav'] ?? [], $key),
            provider: $provider,
            settings: self::settingsOf($data['settings'] ?? [], $key, $permissions),
            switch: $switch,
            path: $path,
            notifications: self::notificationsOf($data['notifications'] ?? [], $key),
            reports: self::reportsOf($data['reports'] ?? [], $key),
            studentLinks: self::studentLinksOf($data['studentLinks'] ?? [], $key, $permissions),
            homeCards: self::homeCardsOf($data['homeCards'] ?? [], $key),
            sourceLinks: self::classListOf($data['sourceLinks'] ?? [], $key, 'sourceLinks', 'source link', SourceLink::class),
            partyLabels: self::classListOf($data['partyLabels'] ?? [], $key, 'partyLabels', 'party label', PartyLabel::class),
            settingsLinks: self::settingsLinksOf($data['settingsLinks'] ?? [], $key),
            approvals: self::classListOf($data['approvals'] ?? [], $key, 'approvals', 'approval queue', ApprovalQueue::class),
            bankLineLinks: self::bankLineLinksOf($data['bankLineLinks'] ?? [], $key, $permissions),
            roleRules: self::roleRulesOf($data['roleRules'] ?? [], $key, $permissions),
            settingGuards: self::classListOf($data['settingGuards'] ?? [], $key, 'settingGuards', 'setting guard', SettingGuard::class),
        );
    }

    /**
     * @param  array<string, string>  $permissions  the module's own permissions (a setting's must be one, or a Platform one)
     * @return array<string, SettingDefinition>
     */
    private static function settingsOf(mixed $value, string $key, array $permissions): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("Module [{$key}] settings must be a map of setting definitions.");
        }

        $settings = [];
        foreach ($value as $name => $data) {
            if (! is_string($name) || ! str_starts_with($name, $key.'.') || ! is_array($data)) {
                throw new InvalidArgumentException("Module [{$key}] settings must be keyed \"{$key}.<name>\" with a definition each.");
            }
            $definition = SettingDefinition::fromArray($name, $data);
            foreach ($definition->permissions as $permission) {
                if (! isset($permissions[$permission]) && ! isset(PermissionRegistry::PLATFORM_PERMISSIONS[$permission])) {
                    throw new InvalidArgumentException("Module [{$key}] setting [{$name}] names [{$permission}], neither its own permission nor a Platform one.");
                }
            }
            $settings[$name] = $definition;
        }

        return $settings;
    }

    /**
     * Each notification type the module sends (ARCHITECTURE 8.3): keyed "{key}.<name>", with a non-empty list of
     * channels, each one of Channel's. A type that names `push` names `inbox` too: a push is only a hint to the inbox.
     *
     * @return array<string, array{channels: list<'sms'|'email'|'inbox'|'push'>}>
     */
    private static function notificationsOf(mixed $value, string $key): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("Module [{$key}] notifications must be a map of notification types.");
        }

        $types = [];
        foreach ($value as $type => $data) {
            if (! is_string($type) || preg_match('/^'.preg_quote($key, '/').'\.[a-z][a-z0-9_]*$/', $type) !== 1 || ! is_array($data)) {
                throw new InvalidArgumentException("Module [{$key}] notifications must be keyed \"{$key}.<name>\" with a definition each.");
            }

            $channels = [];
            foreach (self::stringList($data['channels'] ?? null, $key, "notifications.{$type}.channels") as $channel) {
                $channels[] = (Channel::tryFrom($channel)
                    ?? throw new InvalidArgumentException("Module [{$key}] notification [{$type}] names the unknown channel [{$channel}]."))->value;
            }

            if ($channels === []) {
                throw new InvalidArgumentException("Module [{$key}] notification [{$type}] needs at least one channel.");
            }

            if (in_array(Channel::Push->value, $channels, true) && ! in_array(Channel::Inbox->value, $channels, true)) {
                throw new InvalidArgumentException("Module [{$key}] notification [{$type}] names push without inbox: a push is a hint to the inbox.");
            }

            $types[$type] = ['channels' => array_values(array_unique($channels))];
        }

        return $types;
    }

    /**
     * Each class the module lists under `reports`: a Report.
     *
     * @return list<class-string<Report>>
     */
    private static function reportsOf(mixed $value, string $key): array
    {
        return self::classListOf($value, $key, 'reports', 'report', Report::class);
    }

    /**
     * Each class the module lists under `homeCards`: a HomeCard.
     *
     * @return list<class-string<HomeCard>>
     */
    private static function homeCardsOf(mixed $value, string $key): array
    {
        return self::classListOf($value, $key, 'homeCards', 'home card', HomeCard::class);
    }

    /**
     * The classes the module lists under $field, each implementing $contract (simplify C12 #15: reports, home cards).
     *
     * @template T of object
     *
     * @param  class-string<T>  $contract
     * @return list<class-string<T>>
     */
    private static function classListOf(mixed $value, string $key, string $field, string $what, string $contract): array
    {
        $classes = [];
        foreach (self::stringList($value, $key, $field) as $class) {
            if (! is_subclass_of($class, $contract)) {
                throw new InvalidArgumentException("Module [{$key}] {$what} [{$class}] is not a ".$contract.'.');
            }
            $classes[] = $class;
        }

        return $classes;
    }

    /**
     * Each page of the module about one student that People's student page links (plan note: a feature module cannot
     * add a tab there, and People must not import it): a route, a label key and a permission of the module's own.
     *
     * @param  array<string, string>  $permissions  the module's own permissions
     * @return list<array{route: string, labelKey: string, permission: string}>
     */
    private static function studentLinksOf(mixed $value, string $key, array $permissions): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException("Module [{$key}] studentLinks must be a list of entries.");
        }

        $links = [];
        foreach ($value as $entry) {
            $field = fn (string $name): string => is_array($entry) && is_string($entry[$name] ?? null) && $entry[$name] !== ''
                ? $entry[$name]
                : throw new InvalidArgumentException("Module [{$key}] studentLinks entries need a string route, labelKey and permission.");
            $link = ['route' => $field('route'), 'labelKey' => $field('labelKey'), 'permission' => $field('permission')];

            if (! array_key_exists($link['permission'], $permissions)) {
                throw new InvalidArgumentException("Module [{$key}] studentLinks permission [{$link['permission']}] is not one of its permissions.");
            }
            $links[] = $link;
        }

        return $links;
    }

    /**
     * Each money settings screen of the module's own that the Money settings page links: a route named "{key}.<name>"
     * and a label key.
     *
     * @return list<array{route: string, labelKey: string}>
     */
    private static function settingsLinksOf(mixed $value, string $key): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException("Module [{$key}] settingsLinks must be a list of entries.");
        }

        $links = [];
        foreach ($value as $entry) {
            $route = is_array($entry) ? ($entry['route'] ?? null) : null;
            $labelKey = is_array($entry) ? ($entry['labelKey'] ?? null) : null;
            if (! is_string($route) || ! str_starts_with($route, $key.'.') || ! is_string($labelKey) || $labelKey === '') {
                throw new InvalidArgumentException("Module [{$key}] settingsLinks entries need a route of its own (\"{$key}.<name>\") and a labelKey.");
            }
            $links[] = ['route' => $route, 'labelKey' => $labelKey];
        }

        return $links;
    }

    /**
     * Each form of the module's own that records from a bank line (plan M4): a route named "{key}.<name>", a label key,
     * a permission of its own and a direction, `in` or `out`.
     *
     * @param  array<string, string>  $permissions  the module's own permissions
     * @return list<array{route: string, labelKey: string, permission: string, direction: 'in'|'out'}>
     */
    private static function bankLineLinksOf(mixed $value, string $key, array $permissions): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException("Module [{$key}] bankLineLinks must be a list of entries.");
        }

        $links = [];
        foreach ($value as $entry) {
            $field = fn (string $name): string => is_array($entry) && is_string($entry[$name] ?? null) && $entry[$name] !== ''
                ? $entry[$name]
                : throw new InvalidArgumentException("Module [{$key}] bankLineLinks entries need a string route, labelKey, permission and direction.");
            [$route, $labelKey, $permission, $direction] = [$field('route'), $field('labelKey'), $field('permission'), $field('direction')];
            if (! str_starts_with($route, $key.'.') || ! array_key_exists($permission, $permissions) || ($direction !== 'in' && $direction !== 'out')) {
                throw new InvalidArgumentException("Module [{$key}] bankLineLinks entries need a route of its own (\"{$key}.<name>\"), one of its permissions and the direction 'in' or 'out'.");
            }
            $links[] = ['route' => $route, 'labelKey' => $labelKey, 'permission' => $permission, 'direction' => $direction];
        }

        return $links;
    }

    /**
     * The module's rules for the Roles screen. Every key is one of its own permissions, except that a derived key's
     * source and a money control's approver may also be a Platform one (as a setting's permission may).
     *
     * @param  array<string, string>  $permissions  the module's own permissions
     * @return array{adminKeeps: list<string>, together: list<array{permissions: list<string>, labelKey: string}>, derived: array<string, list<string>>, moneyControls: list<array{0: string, 1: string}>}
     */
    private static function roleRulesOf(mixed $value, string $key, array $permissions): array
    {
        if (! is_array($value) || array_diff(array_keys($value), array_keys(self::NO_ROLE_RULES)) !== []) {
            throw new InvalidArgumentException("Module [{$key}] roleRules must be a map of adminKeeps, together, derived and moneyControls.");
        }

        $own = function (string $permission, string $field, bool $orPlatform = false) use ($key, $permissions): string {
            if (isset($permissions[$permission]) || ($orPlatform && isset(PermissionRegistry::PLATFORM_PERMISSIONS[$permission]))) {
                return $permission;
            }

            throw new InvalidArgumentException("Module [{$key}] roleRules.{$field} names [{$permission}], not one of its own permissions".($orPlatform ? ' nor a Platform one.' : '.'));
        };

        $adminKeeps = array_map(fn (string $permission): string => $own($permission, 'adminKeeps'), self::stringList($value['adminKeeps'] ?? [], $key, 'roleRules.adminKeeps'));

        $together = [];
        $sets = $value['together'] ?? [];
        if (! is_array($sets) || ! array_is_list($sets)) {
            throw new InvalidArgumentException("Module [{$key}] roleRules.together must be a list of sets.");
        }
        foreach ($sets as $set) {
            $labelKey = is_array($set) ? ($set['labelKey'] ?? null) : null;
            $members = self::stringList(is_array($set) ? ($set['permissions'] ?? null) : null, $key, 'roleRules.together.permissions');
            if (! is_string($labelKey) || $labelKey === '' || count(array_unique($members)) < 2) {
                throw new InvalidArgumentException("Module [{$key}] roleRules.together sets need two or more permissions and a labelKey.");
            }
            $together[] = ['permissions' => array_map(fn (string $permission): string => $own($permission, 'together'), array_values(array_unique($members))), 'labelKey' => $labelKey];
        }

        $derived = [];
        $rules = $value['derived'] ?? [];
        if (! is_array($rules)) {
            throw new InvalidArgumentException("Module [{$key}] roleRules.derived must be a map of permission => sources.");
        }
        foreach ($rules as $permission => $sources) {
            $sources = self::stringList($sources, $key, 'roleRules.derived');
            if (! is_string($permission) || $sources === []) {
                throw new InvalidArgumentException("Module [{$key}] roleRules.derived must map each permission to one or more sources.");
            }
            $derived[$own($permission, 'derived')] = array_map(fn (string $source): string => $own($source, 'derived', true), $sources);
        }

        $moneyControls = [];
        $pairs = $value['moneyControls'] ?? [];
        if (! is_array($pairs) || ! array_is_list($pairs)) {
            throw new InvalidArgumentException("Module [{$key}] roleRules.moneyControls must be a list of [maker, approver] pairs.");
        }
        foreach ($pairs as $pair) {
            $pair = self::stringList($pair, $key, 'roleRules.moneyControls');
            if (count($pair) !== 2 || $pair[0] === $pair[1]) {
                throw new InvalidArgumentException("Module [{$key}] roleRules.moneyControls entries are [maker, approver], two different permissions.");
            }
            $moneyControls[] = [$own($pair[0], 'moneyControls'), $own($pair[1], 'moneyControls', true)];
        }

        return ['adminKeeps' => $adminKeeps, 'together' => $together, 'derived' => $derived, 'moneyControls' => $moneyControls];
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value, string $key, string $field): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException("Module [{$key}] {$field} must be a list of strings.");
        }

        $items = [];
        foreach ($value as $item) {
            if (! is_string($item)) {
                throw new InvalidArgumentException("Module [{$key}] {$field} must be a list of strings.");
            }
            $items[] = $item;
        }

        return $items;
    }

    /**
     * @return array<string, string>
     */
    private static function stringMap(mixed $value, string $key, string $field): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("Module [{$key}] {$field} must be a map of strings.");
        }

        $items = [];
        foreach ($value as $name => $item) {
            if (! is_string($name) || ! is_string($item)) {
                throw new InvalidArgumentException("Module [{$key}] {$field} must be a map of strings.");
            }
            $items[$name] = $item;
        }

        return $items;
    }

    /**
     * @return array<string, list<string>>
     */
    private static function roleGrants(mixed $value, string $key): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("Module [{$key}] roleGrants must be a map of lists.");
        }

        $grants = [];
        foreach ($value as $role => $permissions) {
            if (! is_string($role)) {
                throw new InvalidArgumentException("Module [{$key}] roleGrants must be keyed by role.");
            }
            $grants[$role] = self::stringList($permissions, $key, "roleGrants.{$role}");
        }

        return $grants;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function navList(mixed $value, string $key): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException("Module [{$key}] nav must be a list of entries.");
        }

        $entries = [];
        foreach ($value as $entry) {
            if (! is_array($entry)) {
                throw new InvalidArgumentException("Module [{$key}] nav must be a list of entries.");
            }
            $typed = [];
            foreach ($entry as $name => $item) {
                if (! is_string($name)) {
                    throw new InvalidArgumentException("Module [{$key}] nav entries must be keyed by string.");
                }
                $typed[$name] = $item;
            }
            $entries[] = $typed;
        }

        return $entries;
    }
}
