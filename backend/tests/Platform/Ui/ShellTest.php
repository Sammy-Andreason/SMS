<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\SwitchBankingOn;
use App\Modules\Payables\Actions\SwitchPayablesOn;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Modules\ModuleList;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\NavItem;
use Tests\Support\ActsInSchool;

/** A school admin in $school whose staff record is named $name; the user row is named something else. */
function namedAdmin(School $school, string $email, string $name): User
{
    $user = ActsInSchool::userWithRole($school, Role::SchoolAdmin, $email);
    inSchool($school, fn () => Staff::query()->where('email', $email)->firstOrFail()->forceFill(['name' => $name])->save());
    $user->forceFill(['display_name' => 'Login Display Name'])->save();

    return $user;
}

it('shows the school, its navigation and the staff record\'s name, never the login\'s display name', function (): void {
    [$a] = twoSchools();
    $user = namedAdmin($a, 'shell@example.com', 'Pema Dorji');
    http()->actingAs($user);

    http()->get("/s/{$a->slug}")->assertOk()
        ->assertSee($a->name)
        ->assertSee('Pema Dorji')
        ->assertDontSee('Login Display Name')
        ->assertSee(__('ui.nav.home'))
        ->assertSee(__('ui.shell.sign_out'))
        ->assertSee('action="'.url('/logout').'"', false)
        // One school only: nothing to switch to.
        ->assertDontSee(__('ui.shell.switch_school'));
});

it('offers Switch school only to someone who is staff in more than one school', function (): void {
    [$a, $b] = twoSchools();
    $user = namedAdmin($a, 'switch@example.com', 'Karma Wangmo');
    ActsInSchool::userWithRole($b, Role::Facilitator, 'switch@example.com');
    http()->actingAs($user);

    http()->get("/s/{$a->slug}")->assertOk()
        ->assertSee(__('ui.shell.switch_school'))
        ->assertSee('href="'.url('/schools').'"', false);
});

it('loads its styles and fonts from the app itself, never from another host', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);

    // /login as a guest (a signed-in user is redirected away from it), then the school page signed in.
    foreach (['/login' => null, "/s/{$a->slug}" => $admin] as $path => $user) {
        if ($user !== null) {
            http()->actingAs($user);
        }
        $html = (string) http()->get($path)->assertOk()->getContent();

        // A real page (so the checks below are about something rendered).
        expect($html)->toContain('<title>');

        expect($html)->not->toMatch('#<link[^>]+href="https?://(?!localhost)#')
            ->and($html)->not->toContain('fonts.googleapis')
            ->and($html)->not->toContain('fonts.bunny');
    }
});

it('names no other host in the stylesheets and scripts it ships', function (): void {
    // The sources always, and the built assets too when a build is present (`npm run build`).
    $files = [
        ...(glob(resource_path('css/*.css')) ?: []),
        ...(glob(resource_path('js/*.js')) ?: []),
        ...(glob(public_path('build/assets/*.{css,js}'), GLOB_BRACE) ?: []),
    ];
    expect($files)->not->toBe([]);

    $hosts = [];
    foreach ($files as $file) {
        // A URL a browser would fetch: in url(), @import, or a quoted string. Comments are prose, not requests.
        $source = preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents($file));
        preg_match_all('#(?:url\(\s*|@import\s+|["\'])\s*["\']?(?:https?:)?//([a-z0-9.-]+)#i', (string) $source, $found);
        foreach ($found[1] as $host) {
            $hosts[basename($file).': '.$host] = true;
        }
    }

    // www.w3.org is the SVG and XML namespace in inline data: URIs: a name, never fetched.
    expect(array_values(array_filter(array_keys($hosts), fn (string $hit): bool => ! str_ends_with($hit, ': www.w3.org'))))->toBe([]);
});

it('highlights the navigation entry of the section a form or tab belongs to', function (): void {
    [$a] = twoSchools();
    http()->actingAs(ActsInSchool::userWithRole($a, Role::SchoolAdmin));

    /** @return list<string> the nav links marked current on $path */
    $current = function (string $path): array {
        preg_match_all('#<a href="([^"]+)" class="ui-nav-link"[^>]*aria-current="page"#', (string) http()->get($path)->assertOk()->getContent(), $m);

        return $m[1];
    };

    $home = url("/s/{$a->slug}");
    $setup = url("/s/{$a->slug}/setup/years");
    $staff = url("/s/{$a->slug}/staff");

    expect($current("/s/{$a->slug}"))->toBe([$home])
        ->and($current("/s/{$a->slug}/setup/years"))->toBe([$setup])
        ->and($current("/s/{$a->slug}/setup/classes"))->toBe([$setup])
        ->and($current("/s/{$a->slug}/setup/subjects/create"))->toBe([$setup])
        ->and($current("/s/{$a->slug}/staff"))->toBe([$staff])
        ->and($current("/s/{$a->slug}/staff/create"))->toBe([$staff]);
});

it('names the screen and the school in each page title, so two tabs on two schools tell apart', function (): void {
    [$a, $b] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin, 'titles@example.com');
    ActsInSchool::userWithRole($b, Role::SchoolAdmin, 'titles@example.com');
    http()->actingAs($user);

    $title = function (string $path): string {
        preg_match('#<title>(.*?)</title>#s', (string) http()->get($path)->assertOk()->getContent(), $m);

        return html_entity_decode(trim($m[1] ?? ''), ENT_QUOTES | ENT_HTML5);
    };

    expect($title("/s/{$a->slug}"))->toBe(__('ui.nav.home').' · '.$a->name)
        ->and($title("/s/{$a->slug}/setup/years"))->toBe(__('school.setup.tabs.years').' · '.$a->name)
        ->and($title("/s/{$a->slug}/setup/classes"))->toBe(__('school.setup.tabs.classes').' · '.$a->name)
        ->and($title("/s/{$a->slug}/setup/sections"))->toBe(__('school.setup.tabs.sections').' · '.$a->name)
        ->and($title("/s/{$a->slug}/setup/subjects"))->toBe(__('school.setup.tabs.subjects').' · '.$a->name)
        ->and($title("/s/{$a->slug}/setup/subjects/create"))->toBe(__('school.setup.subjects.add').' · '.$a->name)
        ->and($title("/s/{$a->slug}/staff"))->toBe(__('people.staff.title').' · '.$a->name)
        ->and($title("/s/{$a->slug}/staff/create"))->toBe(__('people.staff.add').' · '.$a->name)
        // The same screen in the other school carries the other name.
        ->and($title("/s/{$b->slug}/staff"))->toBe(__('people.staff.title').' · '.$b->name);
});

it('groups the menu under headings, and folds it behind a Menu button on a small screen (live test M14, M7)', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    app(SwitchPayablesOn::class)->handle();
    app(SwitchBankingOn::class)->handle();
    ActsInSchool::none();

    $page = http()->actingAs($accountant)->get("/s/{$a->slug}")->assertOk();
    $page->assertSeeInOrder([
        __('ui.nav.group.home'), __('ui.nav.home'),
        __('ui.nav.group.fees'), __('fees.nav.fees'),
        __('ui.nav.group.books'), __('ledger.nav.books_setup'), __('ledger.nav.journals'),
        __('ui.nav.group.payables'), __('payables.nav.payables'),
        __('ui.nav.group.banking'), __('banking.nav.reconcile'),
    ])
        ->assertSee(__('ui.shell.menu'))
        ->assertSee('aria-controls="school-nav"', false);
});

it('puts every module menu entry under one of the menu\'s headings (live test M14)', function (): void {
    foreach (app(ModuleList::class)->all as $manifest) {
        foreach ($manifest->nav as $entry) {
            $item = NavItem::fromManifest($manifest->key, $entry);
            expect($item->group)->toBeIn(NavItem::GROUPS, "{$manifest->key}: {$item->route}");
        }
    }
});
