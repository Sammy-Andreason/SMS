<?php

declare(strict_types=1);

use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Modules\ModuleList;
use App\Platform\Modules\ModuleManifest;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Contracts\NavCondition;
use App\Platform\Ui\Navigation;
use App\Platform\Ui\NavItem;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;

/** The fixture manifest with nav entries, one per fixture permission. */
function navManifest(): ModuleManifest
{
    return ModuleManifest::fromArray([...Fixtures::THINGS_MANIFEST, 'nav' => [
        ['group' => 'school', 'route' => 'fixture.things', 'labelKey' => 'fixture.nav.things', 'icon' => 'list', 'permission' => 'fixture.things.view'],
        ['group' => 'school', 'route' => 'fixture.things.new', 'labelKey' => 'fixture.nav.new', 'icon' => 'plus', 'permission' => 'fixture.things.create'],
    ]]);
}

/**
 * @param  list<Role>  $roles
 * @return list<string>
 */
function navRoutes(array $roles): array
{
    $manifests = [...ModuleRegistry::all(), navManifest()];
    $access = new AccessContext('user', $roles, null, [], null, new PermissionRegistry(new ModuleList($manifests)));

    return array_map(fn (NavItem $item): string => $item->route, (new Navigation(new ModuleList($manifests)))->for($access));
}

it('builds navigation only from items the user may see', function (): void {
    // In a school with no module switched on: a switchable module's entries (the principal's Fee approvals) ask it.
    ActsInSchool::as(School::factory()->create());
    // Home, then each heading's entries in module order: under School, People's students and staff, then Leave
    // balances (Stage 2 part 2 L2, placed after Staff by its `after`, ruling T173) and Staff attendance (D1, also after Staff, so after the
    // balances by its `after`), then People's parents with no
    // email and promotion,
    // School's setup), then the fixture's, then Attendance's reports (B6, attendance.reports.view_own), held attendance, month finalise (the principal's alone) and settings (B7), then the Website start page (shown while the website is off: it is how it
    // gets switched on), then Leave types under the settings heading (Stage 2 part 2 L1), then the Platform's settings and support access (the school admin's alone: support may not grant itself).
    expect(navRoutes([Role::SchoolAdmin]))->toBe(['school.home', 'leave.approvals', 'people.students', 'people.staff', 'leave.balances', 'leave.staff_attendance', 'people.guardians.no_email', 'people.promotion', 'school.setup.years', 'fixture.things', 'fixture.things.new', 'attendance.reports', 'attendance.review', 'attendance.settings', 'website.start', 'leave.types', 'platform.settings.school', 'platform.support'])
        ->and(navRoutes([Role::Support]))->not->toContain('platform.settings.school')
        ->and(navRoutes([Role::Support]))->not->toContain('platform.support')
        // Support has no balances (ruling L16): Staff attendance still shows right after Staff (review N2).
        ->and(navRoutes([Role::Support]))->toBe(['school.home', 'people.students', 'people.staff', 'leave.staff_attendance', 'people.guardians.no_email', 'people.promotion', 'school.setup.years', 'fixture.things', 'fixture.things.new', 'leave.types'])
        ->and(navRoutes([Role::Facilitator]))->toBe(['school.home', 'people.students', 'school.setup.years', 'fixture.things', 'attendance.reports'])
        // The principal's one settings page is the money settings (settings.money.manage).
        ->and(navRoutes([Role::Principal]))->toBe(['school.home', 'leave.approvals', 'people.students', 'people.staff', 'leave.balances', 'leave.staff_attendance', 'school.setup.years', 'fixture.things', 'attendance.reports', 'attendance.review', 'attendance.finalise', 'attendance.settings', 'website.start', 'leave.types', 'platform.settings.money'])
        // A parent may sign in to the school but holds none of these permissions.
        ->and(navRoutes([Role::Parent]))->toBe([])
        ->and(navRoutes([]))->toBe([]);
});

it('carries each entry\'s label, icon and permission from the manifest', function (): void {
    // In a school, as every request is: the school admin's Fees entries (fees.status.view) ask whether fees are on.
    ActsInSchool::as(School::factory()->create());
    $manifests = [...ModuleRegistry::all(), navManifest()];
    $access = new AccessContext('user', [Role::SchoolAdmin], null, [], null, new PermissionRegistry(new ModuleList($manifests)));
    $item = collect((new Navigation(new ModuleList($manifests)))->for($access))->first(fn (NavItem $item): bool => $item->route === 'fixture.things');

    expect([$item?->route, $item?->labelKey, $item?->icon, $item?->permission])
        ->toBe(['fixture.things', 'fixture.nav.things', 'list', 'fixture.things.view']);
});

it('refuses a nav entry without a permission, a route or a known heading', function (array $entry): void {
    $manifest = ModuleManifest::fromArray([...Fixtures::THINGS_MANIFEST, 'nav' => [$entry]]);

    expect(fn () => new Navigation(new ModuleList([$manifest])))->toThrow(LogicException::class);
})->with([
    'no permission' => [['group' => 'school', 'route' => 'x', 'labelKey' => 'x', 'icon' => 'x']],
    'no route' => [['group' => 'school', 'labelKey' => 'x', 'icon' => 'x', 'permission' => 'fixture.things.view']],
    'not a string' => [['group' => 'school', 'route' => 'x', 'labelKey' => 'x', 'icon' => 'x', 'permission' => 1]],
    'no heading (live test M14)' => [['route' => 'x', 'labelKey' => 'x', 'icon' => 'x', 'permission' => 'fixture.things.view']],
    'a heading the menu does not have' => [['group' => 'library', 'route' => 'x', 'labelKey' => 'x', 'icon' => 'x', 'permission' => 'fixture.things.view']],
]);

it('shows Settings to whoever may open any settings page, linking to the first they may', function (): void {
    ActsInSchool::as(School::factory()->create());
    /** @param  list<string>  $librarianGets  platform permissions a fixture manifest grants the librarian */
    $settings = function (Role $role, array $librarianGets = []): ?NavItem {
        $grants = ModuleManifest::fromArray([...Fixtures::THINGS_MANIFEST, 'roleGrants' => ['librarian' => $librarianGets]]);
        $modules = new ModuleList([...ModuleRegistry::all(), $grants]);
        $access = new AccessContext('user', [$role], null, [], null, new PermissionRegistry($modules));

        return collect((new Navigation($modules))->for($access))->first(fn (NavItem $item): bool => $item->labelKey === 'ui.nav.settings');
    };

    // The school admin may open every page: the entry links to the first, the School profile.
    expect([$settings(Role::SchoolAdmin)?->route, $settings(Role::SchoolAdmin)?->permission, $settings(Role::SchoolAdmin)?->active])
        ->toBe(['platform.settings.school', 'settings.school.manage', ['platform.settings.*']])
        // Someone who may open only the Modules page is linked straight to it (before, the entry needed the School
        // profile's permission, so they had no Settings link at all).
        ->and([$settings(Role::Librarian, ['settings.modules.manage'])?->route, $settings(Role::Librarian, ['settings.modules.manage'])?->permission])
        ->toBe(['platform.settings.modules', 'settings.modules.manage'])
        // The principal's settings.money.manage opens the money settings (E1), linked straight.
        ->and([$settings(Role::Principal)?->route, $settings(Role::Principal)?->permission])->toBe(['platform.settings.money', 'settings.money.manage'])
        ->and($settings(Role::Librarian, ['settings.money.manage'])?->route)->toBe('platform.settings.money')
        ->and($settings(Role::Facilitator))->toBeNull();
});

it('takes an entry\'s current routes as one pattern or a list of them', function (): void {
    $entry = ['group' => 'school', 'route' => 'fixture.things', 'labelKey' => 'fixture.nav.things', 'icon' => 'list', 'permission' => 'fixture.things.view'];

    expect(NavItem::fromManifest('fixture', $entry)->active)->toBe(['fixture.things', 'fixture.things.*'])
        ->and(NavItem::fromManifest('fixture', [...$entry, 'active' => 'fixture.*'])->active)->toBe(['fixture.*'])
        ->and(NavItem::fromManifest('fixture', [...$entry, 'active' => ['fixture.things', 'fixture.more.*']])->active)->toBe(['fixture.things', 'fixture.more.*'])
        ->and(fn () => NavItem::fromManifest('fixture', [...$entry, 'active' => ['fixture.things', 7]]))->toThrow(LogicException::class, 'is not a route pattern')
        ->and(fn () => NavItem::fromManifest('fixture', [...$entry, 'active' => []]))->toThrow(LogicException::class, 'is not a route pattern');

    // Fees: the start entry is current on the setup lists, not on Fee setup by class, which has its own entry.
    $fees = array_map(fn (array $entry): NavItem => NavItem::fromManifest('fees', $entry), app(ModuleList::class)->manifest('fees')->nav ?? []);
    $current = fn (string $route): array => array_map(fn (NavItem $item): string => $item->route, array_filter($fees, fn (NavItem $item): bool => collect($item->active)->contains(fn (string $pattern): bool => Str::is($pattern, $route))));
    expect(array_values($current('fees.setup')))->toBe(['fees.setup'])
        ->and(array_values($current('fees.heads.edit')))->toBe(['fees.start']);
});

/** A nav condition the test switches (L3 review m6). */
final class FixtureNavShown implements NavCondition
{
    public static bool $shows = false;

    public function shows(): bool
    {
        return self::$shows;
    }
}

it('shows an entry with a condition only while it holds, and refuses a condition that is not one (L3 review m6)', function (): void {
    $entry = ['group' => 'school', 'route' => 'fixture.things', 'labelKey' => 'fixture.nav.things', 'icon' => 'list', 'permission' => 'fixture.things.view', 'shownWhen' => FixtureNavShown::class];
    $manifests = [...ModuleRegistry::all(), ModuleManifest::fromArray([...Fixtures::THINGS_MANIFEST, 'nav' => [$entry]])];
    $routes = fn (): array => array_map(fn (NavItem $item): string => $item->route, (new Navigation(new ModuleList($manifests)))->for(
        new AccessContext('user', [Role::SchoolAdmin], null, [], null, new PermissionRegistry(new ModuleList($manifests)))));
    ActsInSchool::as(School::factory()->create());

    FixtureNavShown::$shows = false;
    expect($routes())->not->toContain('fixture.things');
    FixtureNavShown::$shows = true;
    expect($routes())->toContain('fixture.things')
        ->and(fn () => NavItem::fromManifest('fixture', [...$entry, 'shownWhen' => stdClass::class]))->toThrow(LogicException::class, 'is not a NavCondition class');
    FixtureNavShown::$shows = false;
});

/**
 * The routes under the School heading a holder of $roles sees, with the fixture's one nav $entry added.
 *
 * @param  array<string, mixed>  $entry
 * @param  list<Role>  $roles
 * @return list<string>
 */
function schoolRoutesWith(array $entry, array $roles): array
{
    $manifests = [...ModuleRegistry::all(), ModuleManifest::fromArray([...Fixtures::THINGS_MANIFEST, 'nav' => [$entry]])];
    $items = (new Navigation(new ModuleList($manifests)))->for(new AccessContext('user', $roles, null, [], null, new PermissionRegistry(new ModuleList($manifests))));

    return array_values(array_map(fn (NavItem $item): string => $item->route, array_filter($items, fn (NavItem $item): bool => $item->group === 'school' && in_array($item->route, ['people.students', 'people.staff', 'fixture.things', 'school.setup.years', 'leave.balances'], true))));
}

it('places an entry with `after` right after that route under its heading, or at the heading\'s end when that is not shown (ruling T173)', function (): void {
    $entry = ['group' => 'school', 'route' => 'fixture.things', 'labelKey' => 'fixture.nav.things', 'icon' => 'list', 'permission' => 'fixture.things.view', 'after' => 'people.students'];
    ActsInSchool::as(School::factory()->create());

    expect(schoolRoutesWith($entry, [Role::SchoolAdmin]))->toBe(['people.students', 'fixture.things', 'people.staff', 'leave.balances', 'school.setup.years'])
        // Not shown to this role: the heading's end.
        ->and(schoolRoutesWith([...$entry, 'after' => 'people.promotion'], [Role::Facilitator]))->toBe(['people.students', 'school.setup.years', 'fixture.things'])
        ->and(fn () => NavItem::fromManifest('fixture', [...$entry, 'after' => 7]))->toThrow(LogicException::class, 'whose [after] is not a route');
});

it('keeps two entries after one route in manifest order, and refuses an `after` naming no entry of its heading (review minor 9)', function (): void {
    $entry = ['group' => 'school', 'route' => 'fixture.things', 'labelKey' => 'fixture.nav.things', 'icon' => 'list', 'permission' => 'fixture.things.view', 'after' => 'people.students'];
    $second = [...$entry, 'route' => 'fixture.more'];
    $navigation = fn (array ...$entries): Navigation => new Navigation(new ModuleList([...ModuleRegistry::all(), ModuleManifest::fromArray([...Fixtures::THINGS_MANIFEST, 'nav' => $entries])]));
    ActsInSchool::as(School::factory()->create());

    $items = $navigation($entry, $second)->for(new AccessContext('user', [Role::SchoolAdmin], null, [], null, new PermissionRegistry(new ModuleList([...ModuleRegistry::all(), ModuleManifest::fromArray([...Fixtures::THINGS_MANIFEST, 'nav' => [$entry, $second]])]))));
    $school = array_values(array_map(fn (NavItem $item): string => $item->route, array_filter($items, fn (NavItem $item): bool => $item->group === 'school')));
    expect(array_slice($school, 0, 4))->toBe(['people.students', 'fixture.things', 'fixture.more', 'people.staff']);

    // A typo, or a route under another heading, is refused when the navigation is built, not shown at the end.
    expect(fn () => $navigation([...$entry, 'after' => 'people.studnets']))->toThrow(LogicException::class, 'Nav entry [fixture.things] is to show after [people.studnets], which is no entry under its heading.')
        ->and(fn () => $navigation([...$entry, 'after' => 'school.home']))->toThrow(LogicException::class, 'which is no entry under its heading');
});
