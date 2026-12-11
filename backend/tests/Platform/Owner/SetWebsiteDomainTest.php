<?php

declare(strict_types=1);

use App\Platform\Audit\Models\PlatformAuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Owner\Actions\SetWebsiteDomain;
use App\Platform\Owner\Livewire\Schools;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LivewireHttp;

/*
 * The platform owner points a school's own domain at its public website (plan W2, N1): schools.website_domain, set
 * beside the SMS cap, audited in platform_audit_events. Made-up domains only.
 */

afterEach(function (): void {
    ActsInSchool::none();
});

it('stores the domain lowercase without scheme, path or www.', function (string $typed): void {
    [$a] = twoSchools();
    Auth::guard('web')->setUser(platformOwner());

    app(SetWebsiteDomain::class)->handle($a, $typed);

    expect($a->website_domain)->toBe('hillview.test')
        ->and($a->refresh()->website_domain)->toBe('hillview.test');
})->with([
    'plain' => 'hillview.test',
    'spaces and capitals' => '  HillView.TEST ',
    'scheme' => 'https://hillview.test',
    'scheme and path' => 'http://www.hillview.test/about/us?x=1#top',
    'www.' => 'www.hillview.test',
    'trailing slash' => 'hillview.test/',
]);

it('clears the domain with null or nothing, audited once per change', function (): void {
    [$a] = twoSchools();
    $owner = platformOwner();
    Auth::guard('web')->setUser($owner);

    app(SetWebsiteDomain::class)->handle($a, 'hillview.test');
    app(SetWebsiteDomain::class)->handle($a, 'HILLVIEW.test');
    app(SetWebsiteDomain::class)->handle($a, '   ');
    app(SetWebsiteDomain::class)->handle($a, null);

    expect($a->refresh()->website_domain)->toBeNull();
    $events = PlatformAuditEvent::query()->where('action', 'owner.school.website_domain_set')->orderBy('id')->get()->all();
    expect($events)->toHaveCount(2);
    [$set, $cleared] = $events;
    expect($set->school_id_ref)->toBe($a->id)
        ->and($set->actor_user_id)->toBe($owner->id)
        ->and($set->before)->toBe(['website_domain' => null])
        ->and($set->after)->toBe(['website_domain' => 'hillview.test'])
        ->and($cleared->before)->toBe(['website_domain' => 'hillview.test'])
        ->and($cleared->after)->toBe(['website_domain' => null]);
});

it('refuses a domain another school has, an invalid one and a staff host', function (): void {
    [$a, $b] = twoSchools();
    Auth::guard('web')->setUser(platformOwner());
    app(SetWebsiteDomain::class)->handle($b, 'riverside.test');

    expect(refusedWith(fn () => app(SetWebsiteDomain::class)->handle($a, 'riverside.test')))->toBe('domain|owner.schools.domain_taken')
        ->and(refusedWith(fn () => app(SetWebsiteDomain::class)->handle($a, 'https://www.Riverside.test/')))->toBe('domain|owner.schools.domain_taken');

    // Typed text that is only a path, a query or a scheme would otherwise clear a live domain (phase W1 end, W2-m1).
    foreach (['hillview', '/hillview.test', '//hillview.test', 'https://', '/about', '?x=1', '#top', 'hill view.test', 'hillview..test', '-hillview.test', 'hillview-.test', 'hillview.test:8080', 'hill_view.test', 'hillview.test.', 'javascript:alert(1)', str_repeat('a', 250).'.test'] as $invalid) {
        expect(refusedWith(fn () => app(SetWebsiteDomain::class)->handle($a, $invalid)))->toBe('domain|owner.schools.domain_invalid', $invalid);
    }

    // phpunit.xml lists staff.example.test in STAFF_HOSTS; any IP literal is a staff host too.
    foreach (['staff.example.test', 'www.staff.example.test', 'Office.Example.Test', '192.168.1.20', '127.0.0.1'] as $staff) {
        expect(refusedWith(fn () => app(SetWebsiteDomain::class)->handle($a, $staff)))->toBe('domain|owner.schools.domain_staff_host', $staff);
    }

    expect($a->refresh()->website_domain)->toBeNull()
        ->and(PlatformAuditEvent::query()->where('action', 'owner.school.website_domain_set')->count())->toBe(1);
});

it('answers a school that loses a race for its domain as domain_taken', function (): void {
    [$a, $b] = twoSchools();
    Auth::guard('web')->setUser(platformOwner());
    // The other school takes the domain after the check: the unique constraint refuses the save.
    School::saving(function (School $school) use ($a, $b): void {
        if ($school->id === $a->id) {
            DB::table('schools')->where('id', $b->id)->update(['website_domain' => 'hillview.test']);
        }
    });

    expect(refusedWith(fn () => app(SetWebsiteDomain::class)->handle($a, 'hillview.test')))->toBe('domain|owner.schools.domain_taken')
        ->and($a->refresh()->website_domain)->toBeNull();
});

it('keeps the domain rule in the database too: unique, lowercase and shaped as a host name', function (): void {
    [$a, $b] = twoSchools();
    DB::table('schools')->where('id', $a->id)->update(['website_domain' => 'hillview.test']);

    expect(fn () => DB::transaction(fn () => DB::table('schools')->where('id', $b->id)->update(['website_domain' => 'hillview.test'])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('schools')->where('id', $b->id)->update(['website_domain' => 'Riverside.test'])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('schools')->where('id', $b->id)->update(['website_domain' => 'https://riverside.test'])))->toThrow(QueryException::class);
});

it('refuses anyone but the platform owner', function (): void {
    [$a] = twoSchools();
    $owner = platformOwner();

    Auth::guard('web')->setUser(ActsInSchool::userWithRole($a, Role::SchoolAdmin));
    expect(fn () => app(SetWebsiteDomain::class)->handle($a, 'hillview.test'))->toThrow(AuthorizationException::class);

    // On the owner screen: the row action opens the editor; someone else's save is refused.
    Auth::guard('web')->setUser($owner);
    $mounted = Livewire::test(Schools::class)->call('askRowAction', 'website_domain', $a->id)->set('domain', 'hillview.test');
    Auth::guard('web')->setUser(ActsInSchool::userWithRole($a, Role::Principal));
    $mounted->call('saveWebsiteDomain')->assertForbidden();

    expect($a->refresh()->website_domain)->toBeNull()
        ->and(PlatformAuditEvent::query()->where('action', 'owner.school.website_domain_set')->count())->toBe(0);
});

it('the owner sets a domain from the school list', function (): void {
    [$a] = twoSchools();
    $owner = platformOwner();

    http()->actingAs($owner);
    $snapshot = LivewireHttp::snapshot(http()->get('/owner'));
    $opened = LivewireHttp::call($snapshot, 'askRowAction', ['website_domain', $a->id])->assertOk()->assertSee(__('owner.website_domain.title'));
    $refused = LivewireHttp::call(LivewireHttp::nextSnapshot($opened), 'saveWebsiteDomain', [], ['domain' => 'localhost'])
        ->assertOk()->assertSee(__('owner.schools.domain_invalid'));
    LivewireHttp::call(LivewireHttp::nextSnapshot($refused), 'saveWebsiteDomain', [], ['domain' => 'https://www.hillview.test/'])->assertOk();

    expect($a->refresh()->website_domain)->toBe('hillview.test');
    http()->get('/owner')->assertOk()->assertSee('hillview.test');
});
