<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Authorization\AccessContext;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Settings\SchoolModules;

/**
 * The school web's left navigation: the Platform's home, then every module's manifest `nav` entries, in module
 * order, then the Platform's settings and support access. A user sees only the entries whose permission their
 * access in this school grants, and no entry of a switchable module that is off in the current school
 * (SchoolModules). Bound as a singleton in AppServiceProvider from ModuleRegistry.
 */
final readonly class Navigation
{
    /** @var list<NavItem> */
    private array $items;

    /** @var array<string, true> keys of the switchable modules */
    private array $switchable;

    /**
     * @param  list<ModuleManifest>  $manifests
     */
    public function __construct(array $manifests)
    {
        $items = [new NavItem('school.home', 'ui.nav.home', 'home', 'school.structure.view')];
        $switchable = [];

        foreach ($manifests as $manifest) {
            foreach ($manifest->nav as $entry) {
                $items[] = NavItem::fromManifest($manifest->key, $entry);
            }
            if ($manifest->isSwitchable()) {
                $switchable[$manifest->key] = true;
            }
        }

        $items[] = new NavItem('platform.settings.school', 'ui.nav.settings', 'sliders', 'settings.school.manage', 'platform.settings.*');
        $items[] = new NavItem('platform.support', 'ui.nav.support', 'support', 'platform.support.manage');

        $this->items = $items;
        $this->switchable = $switchable;
    }

    /**
     * The entries $access may see. An entry of a switchable module asks SchoolModules (so the current school), and
     * only then.
     *
     * @return list<NavItem>
     */
    public function for(AccessContext $access): array
    {
        return array_values(array_filter($this->items, fn (NavItem $item): bool => $access->can($item->permission)
            && ($item->module === null || ! isset($this->switchable[$item->module]) || app(SchoolModules::class)->isOn($item->module))));
    }
}
