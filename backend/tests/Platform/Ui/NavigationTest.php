<?php

declare(strict_types=1);

use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Ui\Navigation;
use App\Platform\Ui\NavItem;
use Tests\Support\Fixtures;

/** The fixture manifest with nav entries, one per fixture permission. */
function navManifest(): ModuleManifest
{
    return ModuleManifest::fromArray([...Fixtures::THINGS_MANIFEST, 'nav' => [
        ['route' => 'fixture.things', 'labelKey' => 'fixture.nav.things', 'icon' => 'list', 'permission' => 'fixture.things.view'],
        ['route' => 'fixture.things.new', 'labelKey' => 'fixture.nav.new', 'icon' => 'plus', 'permission' => 'fixture.things.create'],
    ]]);
}

/**
 * @param  list<Role>  $roles
 * @return list<string>
 */
function navRoutes(array $roles): array
{
    $manifests = [...ModuleRegistry::all(), navManifest()];
    $access = new AccessContext('user', $roles, null, [], null, new PermissionRegistry($manifests));

    return array_map(fn (NavItem $item): string => $item->route, (new Navigation($manifests))->for($access));
}

it('builds navigation only from items the user may see', function (): void {
    // Home, then each module's entries in module order (People's students, staff and promotion, School's setup), then
    // the fixture's, then the Platform's settings and support access (the school admin's alone: support may not grant
    // itself).
    expect(navRoutes([Role::SchoolAdmin]))->toBe(['school.home', 'people.students', 'people.staff', 'people.promotion', 'school.setup.years', 'fixture.things', 'fixture.things.new', 'platform.settings.school', 'platform.support'])
        ->and(navRoutes([Role::Support]))->not->toContain('platform.settings.school')
        ->and(navRoutes([Role::Support]))->not->toContain('platform.support')
        ->and(navRoutes([Role::Facilitator]))->toBe(['school.home', 'people.students', 'school.setup.years', 'fixture.things'])
        ->and(navRoutes([Role::Principal]))->toBe(['school.home', 'people.students', 'people.staff', 'school.setup.years', 'fixture.things'])
        // A parent may sign in to the school but holds none of these permissions.
        ->and(navRoutes([Role::Parent]))->toBe([])
        ->and(navRoutes([]))->toBe([]);
});

it('carries each entry\'s label, icon and permission from the manifest', function (): void {
    $manifests = [...ModuleRegistry::all(), navManifest()];
    $access = new AccessContext('user', [Role::SchoolAdmin], null, [], null, new PermissionRegistry($manifests));
    $item = collect((new Navigation($manifests))->for($access))->first(fn (NavItem $item): bool => $item->route === 'fixture.things');

    expect([$item?->route, $item?->labelKey, $item?->icon, $item?->permission])
        ->toBe(['fixture.things', 'fixture.nav.things', 'list', 'fixture.things.view']);
});

it('refuses a nav entry without a permission or a route', function (array $entry): void {
    $manifest = ModuleManifest::fromArray([...Fixtures::THINGS_MANIFEST, 'nav' => [$entry]]);

    expect(fn () => new Navigation([$manifest]))->toThrow(LogicException::class);
})->with([
    'no permission' => [['route' => 'x', 'labelKey' => 'x', 'icon' => 'x']],
    'no route' => [['labelKey' => 'x', 'icon' => 'x', 'permission' => 'fixture.things.view']],
    'not a string' => [['route' => 'x', 'labelKey' => 'x', 'icon' => 'x', 'permission' => 1]],
]);
