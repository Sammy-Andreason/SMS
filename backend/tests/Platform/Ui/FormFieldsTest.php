<?php

declare(strict_types=1);

use Livewire\Livewire;
use Tests\Fixtures\Actions\RenameFixtureThing;
use Tests\Fixtures\Livewire\FixtureForm;

it('shows a validation error under its field', function (): void {
    $form = Livewire::test(FixtureForm::class)->set('form.name', 'ab')->call('save');
    $form->assertHasErrors(['form.name']);

    $message = livewireErrors($form)->first('form.name');
    expect($message)->not->toBe('');

    // Under the Name field: after its label and before the next field.
    $form->assertSeeInOrder(['Name', $message, 'Phone'])
        ->assertSeeHtml('id="form-name-error"');
    expect($form->html())->toMatch('/aria-invalid="true"[^>]*aria-describedby="[^"]*form-name-error/');
});

it('shows a FieldError thrown by an Action under the named field', function (): void {
    $action = new RenameFixtureThing;
    app()->instance(RenameFixtureThing::class, $action);

    $taken = Livewire::test(FixtureForm::class)->set('form.name', 'taken')->call('save');
    $taken->assertHasErrors(['form.name']);
    $taken->assertSeeInOrder(['Name', __('school.forbidden'), 'Phone']);

    Livewire::test(FixtureForm::class)->set('form.name', 'free name')->call('save')->assertHasNoErrors();
    expect($action->saved)->toBe(['free name']);
});

it('binds every field component with wire:model and a sticky submit bar', function (): void {
    $html = Livewire::test(FixtureForm::class)->html();

    foreach (['form.name', 'form.phone', 'form.email', 'form.joined', 'form.kind', 'form.tags', 'form.active'] as $name) {
        expect($html)->toContain('wire:model="'.$name.'"');
    }

    expect($html)->toContain('wire:submit="save"')
        ->toContain('type="tel"')
        ->toContain('type="email"')
        ->toContain('type="date"')
        ->toContain('multiple')
        ->toContain('type="checkbox"')
        ->toContain('At least three letters')
        ->toContain('sticky');
});
