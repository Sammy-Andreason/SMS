<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Approvals\ApprovalQueues;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Modules\ModuleList;
use App\Platform\Settings\SchoolModules;
use App\Platform\Settings\SettingsPages;
use App\Platform\Ui\Contracts\NavCondition;
use LogicException;

/**
 * The school web's left navigation: the Platform's home, "Approvals (n)" for a user with a queue to decide (plan
 * M5), then every module's manifest `nav` entries, in module order, then the Platform's settings and support access.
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
        $items = [new NavItem('school.home', 'ui.nav.home', 'home', 'school.structure.view')];

        foreach ($modules->all as $manifest) {
            foreach ($manifest->nav as $entry) {
                $items[] = NavItem::fromManifest($manifest->key, $entry);
            }
        }

        $this->items = $items;
        $this->support = new NavItem('platform.support', 'ui.nav.support', 'support', 'platform.support.manage');
    }

    /**
     * The entries $access may see, in the current school when a module's entry needs it.
     *
     * @return list<NavItem>
     */
    public function for(AccessContext $access): array
    {
        $modules = null;
        $visible = [];

        foreach ($this->items as $i => $item) {
            // Only a switchable module's entry asks SchoolModules (so only then is a current school needed). Its
            // start route, the page that switches it on, shows while it is off too.
            $switch = $item->module === null ? null : $this->modules->manifest($item->module)?->switch;
            $gated = $switch !== null && $item->route !== $switch->startRoute;
            if ($access->can($item->permission) && (! $gated || ($modules ??= app(SchoolModules::class))->isOn((string) $item->module))
                && ($item->shownWhen === null || self::condition($item->shownWhen)->shows())) {
                $visible[] = $item;
            }
            if ($i === 0 && ($inbox = self::inbox($access)) !== null) {
                $visible[] = $inbox;
            }
        }

        $settings = array_values(SettingsPages::for($access))[0] ?? null;
        if ($settings !== null) {
            $visible[] = new NavItem($settings['route'], 'ui.nav.settings', 'sliders', $settings['permission'], 'platform.settings.*');
        }

        if ($access->can($this->support->permission)) {
            $visible[] = $this->support;
        }

        return $visible;
    }

    /**
     * "Approvals (n)", after the home (plan M5): for a holder of approvals.view with a queue to decide in the current
     * school (ApprovalQueues), n being everything waiting for them there; otherwise none, and nothing is counted.
     */
    private static function inbox(AccessContext $access): ?NavItem
    {
        // The queues count for the request's own access (ApprovalQueues), so only for that same user.
        if (! $access->can(PermissionRegistry::APPROVALS_VIEW) || AccessContext::current()?->userId !== $access->userId) {
            return null;
        }
        $queues = app(ApprovalQueues::class);

        return $queues->for() === [] ? null : new NavItem('approvals.inbox', 'ui.nav.approvals', 'list', PermissionRegistry::APPROVALS_VIEW, labelParams: ['count' => $queues->total()]);
    }

    /** @param  class-string<NavCondition>  $class */
    private static function condition(string $class): NavCondition
    {
        $condition = app($class);

        return $condition instanceof NavCondition ? $condition : throw new LogicException("[{$class}] is not a NavCondition.");
    }
}
