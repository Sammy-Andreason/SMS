<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\SwitchFeesOn;
use App\Modules\Fees\Livewire\ConcessionTypes\Form as ConcessionTypeForm;
use App\Modules\Fees\Livewire\FeeHeads\Form as FeeHeadForm;
use App\Modules\Fees\Livewire\FeeHeads\Index as FeeHeadIndex;
use App\Modules\Fees\Livewire\StartFees;
use App\Modules\Fees\Models\FeeConcessionType;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Ledger\Livewire\BooksSetup;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Settings\SchoolModules;
use App\Platform\Settings\Settings;
use App\Platform\Ui\Navigation;
use App\Platform\Ui\NavItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('screens need fees.setup.manage', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    $slug = $a->slug;

    // Before fees are on, only the start page answers: the others are the module's (module:fees).
    http()->actingAs($accountant)->get("/s/{$slug}/fees/start")->assertOk()->assertSee(__('fees.start.title'));
    http()->actingAs($accountant)->get("/s/{$slug}/fees/heads")->assertNotFound();

    ActsInSchool::signedIn($a, $accountant);
    app(SwitchFeesOn::class)->handle(CarbonImmutable::parse('2026-11-01'));
    ActsInSchool::none();
    $head = inSchool($a, fn (): FeeHead => FeeHead::query()->where('code', 'TUI')->sole());
    $type = inSchool($a, fn (): FeeConcessionType => FeeConcessionType::query()->where('name', 'Sibling')->sole());
    $pages = [
        'fees/start', 'fees/heads', 'fees/heads/create', "fees/heads/{$head->id}/edit",
        'fees/concession-types', 'fees/concession-types/create', "fees/concession-types/{$type->id}/edit",
    ];

    foreach ($pages as $page) {
        http()->actingAs($accountant)->get("/s/{$slug}/{$page}")->assertOk();
    }

    // D33: the principal, the school admin, a facilitator and support do not set fees up.
    foreach ([Role::Principal, Role::SchoolAdmin, Role::Facilitator, Role::Support] as $role) {
        $user = ActsInSchool::userWithRole($a, $role);
        foreach ($pages as $page) {
            http()->actingAs($user)->get("/s/{$slug}/{$page}")->assertForbidden();
        }
    }
});

it('the Books setup done page links to switching fees on', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);

    // The done page lists, from the manifests, the modules that need the ledger, each linked to its start page.
    Livewire::test(BooksSetup::class)
        ->assertSee(__('ledger.books.next_modules'))
        ->assertSee(__('fees.module.name'))
        ->assertSee(route('fees.start', ['school' => $a]));

    // Once fees are on, the done page says so beside the link.
    app(SwitchFeesOn::class)->handle(CarbonImmutable::parse('2026-11-01'));
    Livewire::test(BooksSetup::class)
        ->assertSee(__('ledger.books.module_on', ['module' => __('fees.module.name')]))
        ->assertDontSee(__('ledger.books.start_module', ['module' => __('fees.module.name')]));

    // And Fees shows in the navigation while it is off: its one entry is the start page.
    $routes = inSchool($a, fn (): array => array_map(
        fn (NavItem $item): string => $item->route,
        app(Navigation::class)->for(app(SchoolAccess::class)->resolve($accountant, $a)),
    ));
    expect($routes)->toContain('fees.start');
});

it('switches fees on from the start page, the start month defaulting to the switch-over month', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);

    Livewire::test(StartFees::class)
        ->assertSet('startMonth', '2026-11-01')
        ->assertSet('remindOpeningArrears', false)
        ->set('startMonth', '2026-10-01')
        ->call('save')
        ->assertHasErrors('startMonth');
    expect(app(SchoolModules::class)->isOn('fees'))->toBeFalse();

    $saved = Livewire::test(StartFees::class)->set('startMonth', '2026-12-01')->call('save');
    $saved->assertHasNoErrors();
    $saved->assertRedirect();

    expect(app(SchoolModules::class)->isOn('fees'))->toBeTrue()
        ->and(app(Settings::class)->dateOrNull('fees.start_month')?->toDateString())->toBe('2026-12-01');

    // Once started, the page shows it, and still lets the start month be corrected.
    Livewire::test(StartFees::class)
        ->assertSet('startMonth', '2026-12-01')
        ->assertSee(__('fees.start.started_title'))
        ->set('startMonth', '2026-11-01')
        ->call('save')
        ->assertHasNoErrors();
    expect(app(Settings::class)->dateOrNull('fees.start_month')?->toDateString())->toBe('2026-11-01');
});

it('says the ledger is off, not that fees were switched off, when the ledger keeps fees off', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    ActsInSchool::none();
    ActsInSchool::setupAdmin($a);
    app(SwitchModule::class)->handle('ledger', false);
    ActsInSchool::signedIn($a, $accountant);

    Livewire::test(StartFees::class)->call('save')->assertHasNoErrors();

    Livewire::test(StartFees::class)
        ->assertSee(__('fees.start.fees_off'))
        ->assertSee(__('fees.start.ledger_off_hint'))
        ->assertDontSee(__('fees.start.fees_off_hint'));
});

it('tells the accountant to finish Books setup first', function (): void {
    [$a] = twoSchools();
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Accountant));

    Livewire::test(StartFees::class)
        ->assertSee(__('fees.start.books_first'))
        ->assertSee(route('ledger.books.setup', ['school' => $a]))
        // A save sent anyway is SwitchFeesOn's to refuse, under the form.
        ->set('startMonth', '2026-11-01')
        ->call('save')
        ->assertHasErrors('formError');

    // With no month to offer (there is no switch-over month yet), the save still says books first, not "choose the
    // start month".
    $screen = Livewire::test(StartFees::class)->assertSet('startMonth', '')->call('save')->assertSee(__('fees.start.books_not_set_up'));
    $screen->assertHasErrors('formError');
    $screen->assertHasNoErrors('startMonth');
});

it('adds, edits, archives and restores a fee head on its screens', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    app(SwitchFeesOn::class)->handle(CarbonImmutable::parse('2026-11-01'));

    $created = Livewire::test(FeeHeadForm::class)
        ->set('code', 'TRP')->set('name', 'Trip')->set('basis', 'ad_hoc')->set('appliesTo', 'all')
        ->set('incomeAccount', LedgerChart::account('4060')->id)
        ->assertSet('concessionAccount', LedgerChart::account('4100')->id)
        ->call('save');
    $created->assertHasNoErrors();
    $created->assertRedirect(route('fees.heads', ['school' => $a]));
    $trip = FeeHead::query()->where('code', 'TRP')->sole();

    Livewire::test(FeeHeadForm::class, ['head' => $trip])
        ->assertSet('name', 'Trip')
        ->set('incomeAccount', LedgerChart::account('1200')->id)
        ->call('save')
        ->assertHasErrors('incomeAccount');

    $list = Livewire::test(FeeHeadIndex::class)->assertSee('Trip')->assertSee('Opening balance');
    $list->call('runRowAction', 'archive', $trip->id);
    expect($trip->fresh()?->archived_at)->not->toBeNull();
    $list->call('runRowAction', 'restore', $trip->id);
    expect($trip->fresh()?->archived_at)->toBeNull();

    // The system head offers no archive.
    $opening = FeeHead::query()->where('system_key', 'opening_balance')->sole();
    Livewire::test(FeeHeadIndex::class)->call('runRowAction', 'archive', $opening->id)->assertForbidden();
});

it('adds a concession type on its screen', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    app(SwitchFeesOn::class)->handle(CarbonImmutable::parse('2026-11-01'));

    Livewire::test(ConcessionTypeForm::class)->set('name', 'Sibling')->call('save')->assertHasErrors('name');
    $created = Livewire::test(ConcessionTypeForm::class)->set('name', 'Merit')->call('save');
    $created->assertHasNoErrors();
    $created->assertRedirect(route('fees.concession-types', ['school' => $a]));

    expect(FeeConcessionType::query()->where('name', 'Merit')->exists())->toBeTrue();
});

it('sets the default plan on the start page once fees are started, refusing a plan that is none (pilot browser test, minor 21)', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    Livewire::test(StartFees::class)->assertDontSee(__('fees.start.default_plan'));
    Livewire::test(StartFees::class)->set('startMonth', '2026-12-01')->call('save')->assertHasNoErrors();

    $page = Livewire::test(StartFees::class)->assertSee(__('fees.start.default_plan'))->assertSet('defaultPlan', 'monthly');
    $page->set('defaultPlan', 'weekly')->call('saveDefaultPlan')->assertHasErrors('defaultPlan');
    expect(app(Settings::class)->fresh('fees.default_plan')->string('fees.default_plan'))->toBe('monthly');

    $page->set('defaultPlan', 'quarterly')->call('saveDefaultPlan')->assertHasNoErrors();
    $page->assertSee(__('fees.start.default_plan_saved'));
    expect(app(Settings::class)->fresh('fees.default_plan')->string('fees.default_plan'))->toBe('quarterly');
});
