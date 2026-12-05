<?php

declare(strict_types=1);

namespace App\Platform\Settings;

use App\Platform\Modules\ModuleList;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\RouteAccess;

/**
 * The modules' own money settings screens that the Money settings page links (manifest `settingsLinks`; E1 review
 * I2: Fees' reminder schedule, whose Action checks more than the settings' rules): each of a module that is on in the
 * current school, in module order, and only when the viewer may open its route (RouteAccess). Platform names no
 * module: it renders these.
 */
final readonly class SettingsLinks
{
    public function __construct(private ModuleList $modules, private SchoolModules $schoolModules, private RouteAccess $routes, private CurrentSchool $current) {}

    /**
     * @return list<array{url: string, label: string}>
     */
    public function all(): array
    {
        $links = [];
        foreach ($this->modules->all as $manifest) {
            if ($manifest->settingsLinks === [] || ! $this->schoolModules->isOn($manifest->key)) {
                continue;
            }
            foreach ($manifest->settingsLinks as $link) {
                if ($this->routes->mayOpen($link['route'])) {
                    $links[] = ['url' => route($link['route'], ['school' => $this->current->require()]), 'label' => (string) __($link['labelKey'])];
                }
            }
        }

        return $links;
    }
}
