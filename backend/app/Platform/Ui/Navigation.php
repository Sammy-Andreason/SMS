<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Approvals\InboxShown;
use App\Platform\Approvals\Livewire\Inbox;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Modules\ModuleList;
use App\Platform\Settings\SchoolModules;
use App\Platform\Settings\SettingsPages;
use App\Platform\Ui\Contracts\NavCondition;
use LogicException;

/**
 * The school web's left navigation: the Platform's home, "Approvals (n)" for a user with a queue to decide (plan
 * M5), then every module's manifest `nav` entries, in module order (an entry with `after` right after that route), then
 * the Platform's settings and support access.
 * A user sees only the entries whose permission their access in this school grants. Of a module that is off in the current school (SchoolModules) they see only the
 * entry of its start route (`switch.startRoute`), the page that switches it on. The Settings entry shows to whoever
 * may open any settings page, and links to the first one they may. An entry with a `shownWhen` condition shows only
 * while it holds (asked last, in the current school). A singleton (AppServiceProvider), built from the
 * ModuleList.
 */
final readonly class Navigation
{
    /** @var list<NavItem> home, then the modules' entries */
    private array $items;

    private NavItem $support;

    public function __construct(private ModuleList $modules)
    {
        $items = [
            new NavItem('school.home', 'ui.nav.home', 'home', PermissionRegistry::HOME_VIEW),
            // "Approvals (n)" (plan M5): for a holder of approvals.view with a queue to decide; the Shell fills in n.
            new NavItem(Inbox::ROUTE, 'ui.nav.approvals', 'list', PermissionRegistry::APPROVALS_VIEW, shownWhen: InboxShown::class, group: 'home'),
        ];

        foreach ($modules->all as $manifest) {
            foreach ($manifest->nav as $entry) {
                $items[] = NavItem::fromManifest($manifest->key, $entry);
            }
        }

        // An `after` names an entry under the same heading, or a typo would put the entry at its heading's end unseen.
        foreach ($items as $item) {
            $target = array_filter($items, fn (NavItem $other): bool => $other->route === $item->after && $other->group === $item->group);
            if ($item->after !== null && $target === []) {
                throw new LogicException("Nav entry [{$item->route}] is to show after [{$item->after}], which is no entry under its heading.");
            }
        }

        $this->items = $items;
        $this->support = new NavItem('platform.support', 'ui.nav.support', 'support', 'platform.support.manage', group: 'settings');
    }

    /**
     * The entries $access may see, in the current school when a module's entry needs it, by heading in the order of
     * NavItem::GROUPS (in manifest order within one; live test M14).
     *
     * @return list<NavItem>
     */
    public function for(AccessContext $access): array
    {
        $modules = null;
        $visible = [];

        foreach ($this->items as $item) {
            // Only a switchable module's entry asks SchoolModules (so only then is a current school needed). Its
            // start route, the page that switches it on, shows while it is off too.
            $switch = $item->module === null ? null : $this->modules->manifest($item->module)?->switch;
            $gated = $switch !== null && $item->route !== $switch->startRoute;
            if ($access->can($item->permission) && (! $gated || ($modules ??= app(SchoolModules::class))->isOn((string) $item->module))
                && ($item->shownWhen === null || self::condition($item->shownWhen)->shows())) {
                $visible[] = $item;
            }
        }

        $settings = array_values(SettingsPages::for($access))[0] ?? null;
        if ($settings !== null) {
            $visible[] = new NavItem($settings['route'], 'ui.nav.settings', 'sliders', $settings['permission'], 'platform.settings.*', group: 'settings');
        }

        if ($access->can($this->support->permission)) {
            $visible[] = $this->support;
        }

        usort($visible, fn (NavItem $a, NavItem $b): int => array_search($a->group, NavItem::GROUPS, true) <=> array_search($b->group, NavItem::GROUPS, true));

        return self::placeAfter($visible);
    }

    /**
     * Moves each entry with an `after` right after that route's entry under its heading (after any placed there before
     * it, so two keep their manifest order), or to its heading's end when that entry is not shown; every other entry
     * keeps its order.
     *
     * @param  list<NavItem>  $items
     * @return list<NavItem>
     */
    private static function placeAfter(array $items): array
    {
        $placed = array_values(array_filter($items, fn (NavItem $item): bool => $item->after === null));

        foreach ($items as $item) {
            if ($item->after === null) {
                continue;
            }

            // The `after` entry under its heading, else the heading's last entry, else (an empty heading) the last
            // entry of the headings before it.
            $rank = array_search($item->group, NavItem::GROUPS, true);
            $after = null;
            $last = null;
            $before = -1;
            foreach ($placed as $index => $other) {
                if ($other->group === $item->group) {
                    $last = $index;
                    $after = $other->route === $item->after || ($after === $index - 1 && $other->after === $item->after) ? $index : $after;
                } elseif (array_search($other->group, NavItem::GROUPS, true) < $rank) {
                    $before = $index;
                }
            }
            array_splice($placed, ($after ?? $last ?? $before) + 1, 0, [$item]);
        }

        return $placed;
    }

    /** @param  class-string<NavCondition>  $class */
    private static function condition(string $class): NavCondition
    {
        $condition = app($class);

        return $condition instanceof NavCondition ? $condition : throw new LogicException("[{$class}] is not a NavCondition.");
    }
}
