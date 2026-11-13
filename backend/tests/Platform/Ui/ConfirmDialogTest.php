<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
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
        ->assertSet('confirmingAction', 'close')
        ->assertSet('confirmingRowId', $thing->id);

    $table->call('confirmRowAction')->assertHasErrors('reason');
    expect($status())->toBe('open');

    // Fewer than five characters (after trimming) is not a reason.
    $table->set('reason', '  abc  ')->call('confirmRowAction')->assertHasErrors('reason');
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
