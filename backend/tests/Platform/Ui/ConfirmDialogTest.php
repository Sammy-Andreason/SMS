<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ViewErrorBag;
use Livewire\Livewire;
use Tests\Fixtures\Livewire\FixtureTable;
use Tests\Fixtures\Models\FixtureParent;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;

beforeEach(function (): void {
    Fixtures::enable();
});

afterEach(function (): void {
    ActsInSchool::none();
});

it('requires a reason when the row action asks for one', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $thing = inSchool($a, fn (): FixtureParent => FixtureParent::factory()->create(['status' => 'open']));
    ActsInSchool::signedIn($a, $user);
    $status = fn (): mixed => FixtureParent::query()->whereKey($thing->id)->value('status');

    $table = Livewire::test(FixtureTable::class)
        ->assertDontSee('fixture.things.close_confirm')
        ->call('askRowAction', 'close', $thing->id)
        // The dialog shows the action's own (translated) message and a reason box.
        ->assertSee('fixture.things.close_confirm')
        ->assertSeeHtml('wire:model="reason"')
        // The kit's own words for the box, unless the action names others (RowAction::reasonWords).
        ->assertSee([__('ui.confirm.reason_label'), __('ui.confirm.reason_hint')])
        ->assertSet('confirmingAction', 'close')
        ->assertSet('confirmingRowId', $thing->id);

    $table->call('confirmRowAction')->assertHasErrors('reason');
    expect($status())->toBe('open');

    // Fewer than five characters (after trimming) is not a reason.
    $table->set('reason', '  abc  ')->call('confirmRowAction')->assertHasErrors(['reason' => __('ui.confirm.reason_required', ['min' => 5])]);
    expect($status())->toBe('open');

    $table->set('reason', 'Closed after review')->call('confirmRowAction')->assertHasNoErrors();
    $table->assertSet('confirmingAction', null)
        ->assertSet('confirmingRowId', null)
        ->assertSet('reason', '');
    expect($status())->toBe('closed');
});

it('requires the reason on a direct call too, and lets the dialog be cancelled', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $thing = inSchool($a, fn (): FixtureParent => FixtureParent::factory()->create(['status' => 'open']));
    ActsInSchool::signedIn($a, $user);

    // Skipping the dialog does not skip the reason.
    Livewire::test(FixtureTable::class)->call('runRowAction', 'close', $thing->id)->assertHasErrors('reason');
    Livewire::test(FixtureTable::class)->call('runRowAction', 'close', $thing->id, 'tiny')->assertHasErrors('reason');

    Livewire::test(FixtureTable::class)
        ->call('askRowAction', 'close', $thing->id)
        ->call('cancelRowAction')
        ->assertSet('confirmingAction', null)
        ->assertDontSee('fixture.things.close_confirm');

    expect(FixtureParent::query()->whereKey($thing->id)->value('status'))->toBe('open');
});

it('refuses a reason longer than the limit, in the dialog and on a direct call', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $thing = inSchool($a, fn (): FixtureParent => FixtureParent::factory()->create(['status' => 'open']));
    ActsInSchool::signedIn($a, $user);

    $table = Livewire::test(FixtureTable::class)->call('askRowAction', 'close', $thing->id)
        // The box says so too, so a paste is cut short before it is sent.
        ->assertSeeHtml('maxlength="500"');

    $table->set('reason', str_repeat('x', 501))->call('confirmRowAction')->assertHasErrors('reason');
    $table->assertSee(__('ui.confirm.reason_too_long', ['max' => 500]));
    Livewire::test(FixtureTable::class)->call('runRowAction', 'close', $thing->id, str_repeat('x', 501))->assertHasErrors('reason');
    expect(FixtureParent::query()->whereKey($thing->id)->value('status'))->toBe('open');

    // Exactly the limit is a reason.
    $table->set('reason', str_repeat('x', 500))->call('confirmRowAction')->assertHasNoErrors();
    expect(FixtureParent::query()->whereKey($thing->id)->value('status'))->toBe('closed');
});

it('shows a row action\'s warning only for the row it is about', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $mine = inSchool($a, fn (): FixtureParent => FixtureParent::factory()->create(['name' => 'mine', 'status' => 'open']));
    $other = inSchool($a, fn (): FixtureParent => FixtureParent::factory()->create(['name' => 'other', 'status' => 'open']));
    ActsInSchool::signedIn($a, $user);

    Livewire::test(FixtureTable::class)->call('askRowAction', 'close', $mine->id)
        ->assertSee('fixture.things.close_confirm')->assertSee('fixture.things.close_own');
    Livewire::test(FixtureTable::class)->call('askRowAction', 'close', $other->id)
        ->assertSee('fixture.things.close_confirm')->assertDontSee('fixture.things.close_own');
});

it('opens as a dialog that traps focus, closes on Escape and names its message', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $thing = inSchool($a, fn (): FixtureParent => FixtureParent::factory()->create(['status' => 'open']));
    ActsInSchool::signedIn($a, $user);

    Livewire::test(FixtureTable::class)->call('askRowAction', 'close', $thing->id)
        ->assertSeeHtml('role="alertdialog"')
        ->assertSeeHtml('x-trap.noscroll.inert="true"')
        ->assertSeeHtml('x-on:keydown.escape.window="$wire.cancelRowAction()"')
        ->assertSeeHtml('aria-labelledby="confirm-dialog-message"');
});

it('closes the dialog and shows the refusal above the table when the Action refuses the row', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $locked = inSchool($a, fn (): FixtureParent => FixtureParent::factory()->create(['name' => 'locked', 'status' => 'open']));
    ActsInSchool::signedIn($a, $user);

    $table = Livewire::test(FixtureTable::class)
        ->call('askRowAction', 'close', $locked->id)
        ->set('reason', 'a good reason')
        ->call('confirmRowAction')
        ->assertSet('confirmingAction', null);
    $table->assertHasErrors('rowAction');
    $table->assertSee('fixture.things.locked')->assertDontSee('fixture.things.close_confirm');
});

it('marks a required reason with a star and as required, and an optional one with neither (browser test M12)', function (): void {
    // Shared by the web middleware on a real page.
    view()->share('errors', new ViewErrorBag);
    $required = (string) Blade::render('<x-ui::confirm-dialog message="Archive it?" reason />');
    $optional = (string) Blade::render('<x-ui::confirm-dialog message="Approve it?" reason :reason-required="false" />');
    $none = (string) Blade::render('<x-ui::confirm-dialog message="Grant it?" />');
    $star = '<span class="text-bad" aria-hidden="true">*</span>';

    expect($required)->toContain($star)->toContain('aria-required="true"');
    expect(str_contains($optional, $star) || str_contains($optional, 'aria-required') || str_contains($none, $star))->toBeFalse();
});

it('stars the reason of a row action that asks for one (browser test M12)', function (): void {
    [$a] = twoSchools();
    $thing = inSchool($a, fn (): FixtureParent => FixtureParent::factory()->create(['status' => 'open']));
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::SchoolAdmin));

    Livewire::test(FixtureTable::class)->call('askRowAction', 'close', $thing->id)
        ->assertSeeHtml('<span class="text-bad" aria-hidden="true">*</span>')->assertSeeHtml('aria-required="true"');
});
