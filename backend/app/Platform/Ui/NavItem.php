<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Contracts\NavCondition;
use LogicException;

/** One entry of the school web's left navigation, from a module manifest's `nav` (or the Platform's own home). */
final readonly class NavItem
{
    /** @var list<string> the route patterns this entry is current on */
    public array $active;

    /**
     * @param  string|list<string>|null  $active  the route pattern(s) the entry is current on (`school.setup.*`); by
     *                                            default its route and the routes under it (`people.staff`, `people.staff.*`)
     * @param  string|null  $module  the key of the module whose manifest declares the entry (null for the Platform's)
     * @param  class-string<NavCondition>|null  $shownWhen  when the entry shows beyond its permission (none: always)
     * @param  array<string, string|int>  $labelParams  the label's replacements (the approvals entry's count)
     */
    public function __construct(
        public string $route,
        public string $labelKey,
        public string $icon,
        public string $permission,
        string|array|null $active = null,
        public ?string $module = null,
        public ?string $shownWhen = null,
        public array $labelParams = [],
    ) {
        $this->active = match (true) {
            $active === null => [$route, $route.'.*'],
            is_string($active) => [$active],
            default => $active,
        };
    }

    /**
     * @param  array<string, mixed>  $entry  a manifest `nav` entry: route, labelKey, icon, permission, optional active
     *                                       (a route pattern, or a non-empty list of them), optional shownWhen (a
     *                                       NavCondition class)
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

        return new self($field('route'), $field('labelKey'), $field('icon'), $field('permission'), $active, $module, $shownWhen);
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
