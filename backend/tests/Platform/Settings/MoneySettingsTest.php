<?php

declare(strict_types=1);

use App\Modules\Payables\Actions\SwitchPayablesOn;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\RoleRules;
use App\Platform\Modules\ModuleList;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Settings\Livewire\MoneySettings;
use App\Platform\Settings\SchoolModules;
use App\Platform\Settings\Settings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\RouteWalker;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('registers the payables money settings with their defaults (D40, D41)', function (): void {
    [$a] = twoSchools();
    ActsInSchool::as($a);
    $settings = app(Settings::class);

    expect($settings->money('payables.bill.approval_limit')->equals(Money::ngultrum(10_000)))->toBeTrue()
        ->and($settings->bool('payables.bill.photo_required'))->toBeTrue()
        ->and($settings->money('payables.petty_cash.float')->equals(Money::ngultrum(10_000)))->toBeTrue()
        ->and($settings->money('payables.petty_cash.voucher_limit')->equals(Money::ngultrum(2_000)))->toBeTrue()
        ->and($settings->string('payables.voucher.format'))->toBe('PV-{FY}-{000000}')
        ->and($settings->string('payables.petty_cash.format'))->toBe('PC-{FY}-{000000}');

    foreach (['payables.bill.approval_limit', 'payables.bill.photo_required', 'payables.petty_cash.float', 'payables.petty_cash.voucher_limit', 'payables.voucher.format', 'payables.petty_cash.format'] as $key) {
        expect($settings->definition($key)->permissions)->toBe(['settings.money.manage']);
    }
});

it('the accountant cannot change the approval limit; the principal can', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    app(SwitchPayablesOn::class)->handle();
    $slug = $a->slug;
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    ActsInSchool::none();

    http()->actingAs($accountant)->get("/s/{$slug}/settings/money")->assertForbidden();
    http()->actingAs($principal)->get("/s/{$slug}/settings/money")->assertOk()->assertSee(__('settings.money.title'));

    // Nor round the page: SaveSetting itself asks for settings.money.manage.
    ActsInSchool::signedIn($a, $accountant);
    expect(fn () => app(SaveSetting::class)->handle('payables.bill.approval_limit', 5_000_00))->toThrow(AuthorizationException::class)
        ->and(app(Settings::class)->money('payables.bill.approval_limit')->equals(Money::ngultrum(10_000)))->toBeTrue();
    Livewire::test(MoneySettings::class)->assertForbidden();

    ActsInSchool::signedIn($a, $principal);
    Livewire::test(MoneySettings::class)
        ->assertSet('values.payables_bill_approval_limit', '10,000')
        ->set('values.payables_bill_approval_limit', '25,000')
        ->set('values.payables_bill_photo_required', false)
        ->call('save')
        ->assertHasNoErrors();

    $settings = app(Settings::class);
    $settings->forget();
    expect($settings->money('payables.bill.approval_limit')->equals(Money::ngultrum(25_000)))->toBeTrue()
        ->and($settings->bool('payables.bill.photo_required'))->toBeFalse()
        // Audited under the principal's name, so the bill's second guard (M9) can read who changed it.
        ->and(dbStrings("select actor_user_id::text from audit_events where action like 'platform.school_setting.%' and after::text like '%approval_limit%'"))->toBe([$principal->id]);

    // A save that changes one setting records only that one: the approval limit's trail still names one change.
    Livewire::test(MoneySettings::class)->set('values.payables_petty_cash_float', '12,000')->call('save')->assertHasNoErrors();
    expect(dbStrings("select action from audit_events where action like 'platform.school_setting.%' and after::text like '%approval_limit%'"))->toHaveCount(1)
        ->and(dbStrings("select action from audit_events where action like 'platform.school_setting.%' and after::text like '%voucher.format%'"))->toBe([])
        ->and(app(Settings::class)->fresh('payables.petty_cash.float')->money('payables.petty_cash.float')->equals(Money::ngultrum(12_000)))->toBeTrue();

    // Mounted by the principal, saved by the accountant: refused (access is resolved per request).
    $mounted = Livewire::test(MoneySettings::class);
    ActsInSchool::signedIn($a, $accountant);
    $mounted->set('values.payables_bill_approval_limit', '1')->call('save')->assertForbidden();
    expect(app(Settings::class)->fresh('payables.bill.approval_limit')->money('payables.bill.approval_limit')->equals(Money::ngultrum(25_000)))->toBeTrue();
});

it('lists the money settings of the modules that are on, by module, and checks what is typed', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    ActsInSchool::signedIn($a, $principal);

    // Payables off: its settings are not shown; the ledger's (on since Books setup) are.
    Livewire::test(MoneySettings::class)
        ->assertSee(__('modules.ledger.name'))
        ->assertSee(__('settings.money.label.ledger.manual_journal.needs_approval'))
        ->assertDontSee(__('modules.payables.name'))
        ->assertDontSee(__('settings.money.label.payables.bill.approval_limit'))
        // The reminder settings are the Reminders screen's, whose Action checks more than the settings' rules.
        ->assertDontSee('fees_reminders_template');

    ActsInSchool::setupAdmin($a);
    app(SwitchModule::class)->handle('payables', true);
    ActsInSchool::signedIn($a, $principal);

    Livewire::test(MoneySettings::class)
        ->assertSee(__('modules.payables.name'))
        ->assertSee(__('settings.money.label.payables.petty_cash.voucher_limit'))
        ->set('values.payables_petty_cash_voucher_limit', 'two thousand')
        ->call('save')
        ->assertHasErrors(['values.payables_petty_cash_voucher_limit']);

    Livewire::test(MoneySettings::class)
        ->set('values.payables_voucher_format', 'PV-{FY}')
        ->call('save')
        ->assertHasErrors(['values.payables_voucher_format']);

    expect(app(Settings::class)->fresh('payables.voucher.format')->string('payables.voucher.format'))->toBe('PV-{FY}-{000000}')
        ->and(app(Settings::class)->money('payables.petty_cash.voucher_limit')->equals(Money::ngultrum(2_000)))->toBeTrue();
});

it('a form opened before another holder saved does not undo their change (E1 review I3)', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    app(SwitchPayablesOn::class)->handle();
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);

    // Both open the page while the limit is Nu. 10,000.
    ActsInSchool::signedIn($a, $principal);
    $principalsForm = Livewire::test(MoneySettings::class);
    ActsInSchool::signedIn($a, $admin);
    Livewire::test(MoneySettings::class)->set('values.payables_bill_approval_limit', '20,000')->call('save')->assertHasNoErrors();

    // The principal changes only the float: the limit stays the school admin's 20,000, changed by them alone.
    ActsInSchool::signedIn($a, $principal);
    $principalsForm->set('values.payables_petty_cash_float', '12,000')->call('save')->assertHasNoErrors();

    $settings = app(Settings::class);
    expect($settings->fresh('payables.bill.approval_limit')->money('payables.bill.approval_limit')->equals(Money::ngultrum(20_000)))->toBeTrue()
        ->and($settings->fresh('payables.petty_cash.float')->money('payables.petty_cash.float')->equals(Money::ngultrum(12_000)))->toBeTrue()
        ->and(dbStrings("select actor_user_id::text from audit_events where action like 'platform.school_setting.%' and after::text like '%approval_limit%'"))->toBe([$admin->id]);

    // The values it loaded are the server's own: the browser cannot rewrite them.
    expect(fn () => $principalsForm->set('loaded.payables_bill_approval_limit', 1))->toThrow(CannotUpdateLockedPropertyException::class);

    // Once saved, the form shows what is in force now, the school admin's limit too, and a second save keeps it.
    $principalsForm->assertSet('values.payables_bill_approval_limit', Money::ngultrum(20_000)->formatShort())
        ->assertSet('loaded.payables_bill_approval_limit', Money::ngultrum(20_000)->chhetrum)
        ->set('values.payables_petty_cash_float', '13,000')->call('save')->assertHasNoErrors();
    expect(app(Settings::class)->fresh('payables.bill.approval_limit')->money('payables.bill.approval_limit')->equals(Money::ngultrum(20_000)))->toBeTrue();
});

it('a money field left blank says an amount is needed (Phase E review, end of plan)', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    app(SwitchPayablesOn::class)->handle();
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Principal));

    Livewire::test(MoneySettings::class)
        ->set('values.payables_petty_cash_float', '  ')
        ->call('save')
        ->assertHasErrors(['values.payables_petty_cash_float' => __('ui.money.required')]);

    expect(app(Settings::class)->fresh('payables.petty_cash.float')->money('payables.petty_cash.float')->equals(Money::ngultrum(10_000)))->toBeTrue();
});

it('shows a nullable money setting blank while it is not set, saves a figure, and clears it again when emptied', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    app(SwitchPayablesOn::class)->handle();
    ActsInSchool::none();
    // Someone who may clear the principal's limit too (Payables' guard, pilot plan B1.2): a director who saves money settings.
    $director = ActsInSchool::userWithCustomRole($a, ['payables.bill.approve_high', 'payables.report.view', 'settings.money.manage']);
    ActsInSchool::signedIn($a, $director);
    $stored = fn (): ?int => app(Settings::class)->fresh('payables.bill.principal_limit')->moneyOrNull('payables.bill.principal_limit')?->chhetrum;

    Livewire::test(MoneySettings::class)
        ->assertSee(__('settings.money.label.payables.bill.principal_limit'))
        ->assertSeeHtml('placeholder="'.e(__('settings.money.not_set')).'"')
        ->assertSet('values.payables_bill_principal_limit', '')
        ->assertSet('loaded.payables_bill_principal_limit', null)
        ->set('values.payables_bill_principal_limit', '50,000')
        ->call('save')
        ->assertHasNoErrors();
    expect($stored())->toBe(Money::ngultrum(50_000)->chhetrum);

    $page = Livewire::test(MoneySettings::class)
        ->assertSet('values.payables_bill_principal_limit', '50,000')
        ->set('values.payables_bill_principal_limit', '  ');
    $page->call('save')->assertHasNoErrors();
    $page->assertSet('values.payables_bill_principal_limit', '');
    expect($stored())->toBeNull()
        // Cleared, not forgotten: the row stays, holding null, and names who cleared it.
        ->and(app(Settings::class)->lastChangedBy('payables.bill.principal_limit'))->toBe($director->id);

    // A figure it cannot read is still refused under the field; a required money field stays required.
    Livewire::test(MoneySettings::class)
        ->set('values.payables_bill_principal_limit', 'fifty')
        ->call('save')
        ->assertHasErrors(['values.payables_bill_principal_limit' => __('ui.money.invalid')]);
});

it('links each module\'s own money settings screen, while the module is on and the viewer may open it (E1 review I2)', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    ActsInSchool::signedIn($a, $principal);

    // Fees off: no link to its reminder schedule.
    Livewire::test(MoneySettings::class)->assertDontSee(route('fees.reminders', ['school' => $a]));

    // Fees on (as its start page would leave it): the link shows, to a viewer whose role may open it.
    RouteWalker::switchModulesOn($a);
    app(SchoolModules::class)->forget();
    Livewire::test(MoneySettings::class)->assertSee(__('fees.reminders.settings_link'))->assertSee(route('fees.reminders', ['school' => $a]));
});

it('links only module routes that take the school alone, so a link never needs a parameter it lacks (Phase E review, end of plan)', function (): void {
    $links = [];
    foreach (app(ModuleList::class)->all as $manifest) {
        foreach ($manifest->settingsLinks as $link) {
            $links[$link['route']] = Route::getRoutes()->getByName($link['route'])?->parameterNames();
        }
    }

    expect($links)->not->toBe([])
        ->and(array_filter($links, fn (?array $parameters): bool => $parameters !== ['school']))->toBe([]);
});

it('tells whoever is refused how a director comes to change the principal\'s limit, and lets that director raise and remove it (full test walk 2, Major 6)', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    app(SwitchPayablesOn::class)->handle();
    ActsInSchool::none();
    // The Director role as the design makes it (spec 3.3): it approves bills above the limit and sees the bills.
    $director = ActsInSchool::userWithCustomRole($a, ['payables.bill.approve_high', 'payables.report.view']);
    $stored = fn (): ?int => app(Settings::class)->fresh('payables.bill.principal_limit')->moneyOrNull('payables.bill.principal_limit')?->chhetrum;
    $field = 'values.payables_bill_principal_limit';
    $moneyTick = __('permission.settings.money.manage');

    // The school admin sets it for the first time, and is then refused a raise and a removal: the message says who may,
    // and names the tick their role needs, by the words the role editor shows.
    ActsInSchool::setupAdmin($a);
    Livewire::test(MoneySettings::class)->set($field, '50,000')->call('save')->assertHasNoErrors();
    $refusal = __('payables.bill.principal_limit.raise_needs_high_approver');
    expect($refusal)->toContain($moneyTick)->toContain(__('permission.payables.bill.approve_high'));
    foreach ([Role::SchoolAdmin, Role::Principal] as $role) {
        ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, $role));
        foreach (['80,000', ''] as $lifted) {
            Livewire::test(MoneySettings::class)->set($field, $lifted)->call('save')->assertHasErrors([$field => $refusal]);
        }
    }
    expect($stored())->toBe(50_000_00);

    // The director's role as first made does not open the page; the tick the message names is one the role editor
    // offers a role of the school's own.
    ActsInSchool::signedIn($a, $director);
    Livewire::test(MoneySettings::class)->assertForbidden();
    $role = inSchool($a, fn (): SchoolRole => SchoolRole::query()->where('name', 'Director')->sole());
    expect(inSchool($a, fn (): array => app(RoleRules::class)->offeredKeys($role)))->toContain('settings.money.manage', 'payables.bill.approve_high');

    // With that tick, the director raises the limit and removes it; the principal still cannot.
    ActsInSchool::none();
    $director = ActsInSchool::userWithCustomRole($a, ['settings.money.manage']);
    ActsInSchool::signedIn($a, $director);
    Livewire::test(MoneySettings::class)->set($field, '80,000')->call('save')->assertHasNoErrors();
    expect($stored())->toBe(80_000_00);
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Principal));
    Livewire::test(MoneySettings::class)->set($field, '90,000')->call('save')->assertHasErrors([$field => $refusal]);
    ActsInSchool::signedIn($a, $director);
    Livewire::test(MoneySettings::class)->set($field, '')->call('save')->assertHasNoErrors();
    expect($stored())->toBeNull();
});
