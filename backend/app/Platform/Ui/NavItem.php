<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Contracts\NavCondition;
use LogicException;

/** One entry of the school web's left navigation, from a module manifest's `nav` (or the Platform's own home). */
final readonly class NavItem
{
    /**
     * The menu's headings, in the order they show (live test M14): Home and approvals; the school's people and set-up;
     * Attendance (its reports, B6); Fees; Books (the ledger and its reports); Payables; Banking; Website (the school's public site); Settings. A
     * manifest's nav entry names one as `group`.
     */
    public const array GROUPS = ['home', 'school', 'attendance', 'fees', 'books', 'payables', 'banking', 'website', 'settings'];

    /** @var list<string> the route patterns this entry is current on */
    public array $active;

    /**
     * @param  string|list<string>|null  $active  the route pattern(s) the entry is current on (`school.setup.*`); by
     *                                            default its route and the routes under it (`people.staff`, `people.staff.*`)
     * @param  string|null  $module  the key of the module whose manifest declares the entry (null for the Platform's)
     * @param  class-string<NavCondition>|null  $shownWhen  when the entry shows beyond its permission (none: always)
     * @param  string  $group  the heading the entry shows under (one of GROUPS)
     * @param  string|null  $after  the route of the entry under the same heading this one shows right after, when it
     *                              shows (else at the heading's end); none: in manifest order
     */
    public function __construct(
        public string $route,
        public string $labelKey,
        public string $icon,
        public string $permission,
        string|array|null $active = null,
        public ?string $module = null,
        public ?string $shownWhen = null,
        public string $group = 'home',
        public ?string $after = null,
    ) {
        if (! in_array($group, self::GROUPS, true)) {
            throw new LogicException("The nav entry [{$route}] names no known group [{$group}].");
        }

        $this->active = match (true) {
            $active === null => [$route, $route.'.*'],
            is_string($active) => [$active],
            default => $active,
        };
    }

    /**
     * @param  array<string, mixed>  $entry  a manifest `nav` entry: route, labelKey, icon, permission, optional active
     *                                       (a route pattern, or a non-empty list of them), optional shownWhen (a
     *                                       NavCondition class), group (one of GROUPS: the heading it shows
     *                                       under), optional after (a route under the same heading
     *                                       to show right after)
     */
    public static function fromManifest(string $module, array $entry): self
    {
        $field = function (string $name) use ($module, $entry): string {
            $value = $entry[$name] ?? null;

            return is_string($value) && $value !== '' ? $value : throw new LogicException("Module [{$module}] has a nav entry without a string [{$name}].");
        };

        $active = self::patterns($module, $entry['active'] ?? null);

        $shownWhen = $entry['shownWhen'] ?? null;
        if ($shownWhen !== null && (! is_string($shownWhen) || ! is_subclass_of($shownWhen, NavCondition::class))) {
            throw new LogicException("Module [{$module}] has a nav entry whose [shownWhen] is not a NavCondition class.");
        }

        $group = $entry['group'] ?? null;
        if (! is_string($group) || ! in_array($group, self::GROUPS, true)) {
            throw new LogicException("Module [{$module}] has a nav entry whose [group] is not one of the menu's headings.");
        }

        $after = $entry['after'] ?? null;
        if ($after !== null && (! is_string($after) || $after === '')) {
            throw new LogicException("Module [{$module}] has a nav entry whose [after] is not a route.");
        }

        return new self($field('route'), $field('labelKey'), $field('icon'), $field('permission'), $active, $module, $shownWhen, $group, $after);
    }

    /**
     * A manifest entry's `active`: null, one route pattern, or a non-empty list of them.
     *
     * @return string|list<string>|null
     */
    private static function patterns(string $module, mixed $active): string|array|null
    {
        if ($active === null || (is_string($active) && $active !== '')) {
            return $active;
        }

        $patterns = [];
        foreach (is_array($active) && array_is_list($active) ? $active : [null] as $pattern) {
            $patterns[] = is_string($pattern) && $pattern !== '' ? $pattern : throw new LogicException("Module [{$module}] has a nav entry whose [active] is not a route pattern.");
        }

        return $patterns !== [] ? $patterns : throw new LogicException("Module [{$module}] has a nav entry whose [active] is not a route pattern.");
    }

    /** The entry's URL in $school (a named route under /s/{school:slug}). */
    public function url(School $school): string
    {
        return route($this->route, ['school' => $school]);
    }
}
