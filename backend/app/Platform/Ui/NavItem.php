<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Tenancy\Models\School;
use LogicException;

/** One entry of the school web's left navigation, from a module manifest's `nav` (or the Platform's own home). */
final readonly class NavItem
{
    public function __construct(
        public string $route,
        public string $labelKey,
        public string $icon,
        public string $permission,
    ) {}

    /**
     * @param  array<string, mixed>  $entry  a manifest `nav` entry: route, labelKey, icon, permission
     */
    public static function fromManifest(string $module, array $entry): self
    {
        $field = function (string $name) use ($module, $entry): string {
            $value = $entry[$name] ?? null;

            return is_string($value) && $value !== '' ? $value : throw new LogicException("Module [{$module}] has a nav entry without a string [{$name}].");
        };

        return new self($field('route'), $field('labelKey'), $field('icon'), $field('permission'));
    }

    /** The entry's URL in $school (a named route under /s/{school:slug}). */
    public function url(School $school): string
    {
        return route($this->route, ['school' => $school]);
    }
}
