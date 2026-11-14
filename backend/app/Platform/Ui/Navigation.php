<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Authorization\AccessContext;
use App\Platform\Modules\ModuleManifest;

/**
 * The school web's left navigation: the Platform's home, then every module's manifest `nav` entries, in module
 * order, then the Platform's support access. A user sees only the entries whose permission their access in this school grants. (Hiding modules a
 * school has not switched on, from school_modules, arrives in Stage 2.) Bound as a singleton in
 * AppServiceProvider from ModuleRegistry.
 */
final readonly class Navigation
{
    /** @var list<NavItem> */
    private array $items;

    /**
     * @param  list<ModuleManifest>  $manifests
     */
    public function __construct(array $manifests)
    {
        $items = [new NavItem('school.home', 'ui.nav.home', 'home', 'school.structure.view')];

        foreach ($manifests as $manifest) {
            foreach ($manifest->nav as $entry) {
                $items[] = NavItem::fromManifest($manifest->key, $entry);
            }
        }

        // The Platform's own last entry: support access, for whoever may grant it (the school admin).
        $items[] = new NavItem('platform.support', 'ui.nav.support', 'support', 'platform.support.manage');

        $this->items = $items;
    }

    /** @return list<NavItem> */
    public function for(AccessContext $access): array
    {
        return array_values(array_filter($this->items, fn (NavItem $item): bool => $access->can($item->permission)));
    }
}
