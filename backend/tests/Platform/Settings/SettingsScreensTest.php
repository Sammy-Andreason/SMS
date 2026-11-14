<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
use App\Platform\Settings\Livewire\Modules;
use App\Platform\Settings\Livewire\SchoolProfile;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\SchoolModules;
use App\Platform\Settings\Settings;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;

afterEach(function (): void {
    ActsInSchool::none();
});

it('shows the module switches to the school admin only', function (): void {
    Fixtures::enableSwitchableModules();
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);

    http()->actingAs($admin)->get("/s/{$a->slug}/settings/modules")->assertOk()
        ->assertSee(__('settings.modules.title'))
        ->assertSee('anchor')->assertSee('annex');

    foreach ([Role::Principal, Role::Accountant, Role::Facilitator, Role::Support] as $role) {
        http()->actingAs(ActsInSchool::userWithRole($a, $role))->get("/s/{$a->slug}/settings/modules")->assertForbidden();
    }

    // The admin switches Anchor on from the screen, through SwitchModule; a refusal shows on the screen.
    ActsInSchool::signedIn($a, $admin);
    $screen = Livewire::test(Modules::class)->call('switch', 'annex', true)->assertSee(__('settings.module.requires'));
    $screen->call('switch', 'anchor', true)->assertSee(__('settings.modules.switched_on'))->assertDontSee(__('settings.module.requires'));
    expect(app(SchoolModules::class)->isOn('anchor'))->toBeTrue();
});

it('saves the school short name and address through the Action', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);

    http()->actingAs($admin)->get("/s/{$a->slug}/settings/school")->assertOk()->assertSee(__('settings.school.title'));
    http()->actingAs(ActsInSchool::userWithRole($a, Role::Principal))->get("/s/{$a->slug}/settings/school")->assertForbidden();

    ActsInSchool::signedIn($a, $admin);
    Livewire::test(SchoolProfile::class)
        ->assertSet('shortName', mb_substr($a->name, 0, 20))
        ->set('shortName', '  Pine Ridge HSS ')
        ->set('addressLines', "Post Box 12\n\n  Thimphu  \n")
        ->call('save')
        ->assertSee(__('settings.school.saved'))
        ->assertHasNoErrors();

    expect(app(Settings::class)->string('school.short_name'))->toBe('Pine Ridge HSS')
        ->and(app(Settings::class)->get('school.address_lines'))->toBe(['Post Box 12', 'Thimphu'])
        // Written by SaveSetting, so audited.
        ->and(auditTrail(SchoolSetting::query()->where('key', 'school.short_name')->firstOrFail()->id))->toHaveCount(1);

    // A refusal shows under its field.
    Livewire::test(SchoolProfile::class)
        ->set('shortName', str_repeat('x', 21))
        ->call('save')
        ->assertHasErrors('shortName');
    expect(app(Settings::class)->string('school.short_name'))->toBe('Pine Ridge HSS');
});
