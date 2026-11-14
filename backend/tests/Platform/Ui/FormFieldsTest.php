<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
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

    foreach (['form.name', 'form.phone', 'form.email', 'form.joined', 'form.kind', 'form.tags', 'form.active', 'form.notes'] as $name) {
        expect($html)->toContain('wire:model="'.$name.'"');
    }

    expect($html)->toContain('wire:submit="save"')
        ->toContain('type="tel"')
        ->toContain('type="email"')
        ->toContain('type="date"')
        ->toContain('multiple')
        ->toContain('type="checkbox"')
        ->toContain('<textarea id="form-notes"')
        ->toContain('At least three letters')
        ->toContain('sticky');
});

it('shows an Action error for a field the screen does not have above the submit bar, never nowhere', function (): void {
    $form = Livewire::test(FixtureForm::class)->set('form.name', 'elsewhere')->call('save');

    // The form has no joinedOn field, so the message would otherwise sit under a key nothing renders.
    $form->assertHasErrors(['formError']);
    $form->assertHasNoErrors(['form.joinedOn']);
    $form->assertSeeInOrder(['Active', __('school.forbidden'), __('ui.form.save')]);
    expect($form->html())->toMatch('/<p[^>]*role="alert"[^>]*>\s*'.preg_quote(__('school.forbidden'), '/').'/');
});

it('announces a field error and asks the form to focus the first invalid field', function (): void {
    $form = Livewire::test(FixtureForm::class)->set('form.name', 'taken')->call('save');

    $form->assertDispatched('ui-form-invalid');
    expect($form->html())->toMatch('/<span id="form-name-error" class="ui-error" role="alert">/')
        ->toContain('x-on:ui-form-invalid.window');

    // A save that goes through asks for nothing.
    Livewire::test(FixtureForm::class)->set('form.name', 'free name')->call('save')->assertNotDispatched('ui-form-invalid');
});

it('marks an invalid checkbox group on its boxes, not on the fieldset', function (): void {
    $errors = (new ViewErrorBag)->put('default', new MessageBag(['roles' => ['Pick one']]));

    // As ShareErrorsFromSession does on a page request.
    view()->share('errors', $errors);

    $html = Blade::render('<x-ui::field.checkboxes name="roles" label="Roles" :options="[\'a\' => \'A\']" />');

    // aria-invalid is not allowed on a fieldset (role group); the boxes carry it, and the message is announced.
    expect($html)->not->toMatch('/<fieldset[^>]*aria-invalid/')
        ->toMatch('/<input type="checkbox"[^>]*aria-invalid="true"/')
        ->toMatch('/<fieldset[^>]*aria-describedby="roles-error"/')
        ->toContain('<span id="roles-error" class="ui-error" role="alert">Pick one</span>');
});

it('drops an earlier refusal when the form is saved again', function (): void {
    app()->instance(RenameFixtureThing::class, new RenameFixtureThing);

    $form = Livewire::test(FixtureForm::class)->set('form.name', 'taken')->call('save');
    $form->assertHasErrors(['form.name']);

    // Another refusal replaces it: the name's message does not stay beside the form's.
    $form->set('form.name', 'elsewhere')->call('save');
    $form->assertHasErrors(['formError']);
    $form->assertHasNoErrors(['form.name']);

    $form->set('form.name', 'free name')->call('save')->assertHasNoErrors();
});

it('names where it showed the refusal, so a screen can open that field\'s step', function (): void {
    app()->instance(RenameFixtureThing::class, new RenameFixtureThing);

    $form = Livewire::test(FixtureForm::class)->set('form.name', 'taken')->call('save');
    expect($form->get('refusedAt'))->toBe('form.name');

    $form->set('form.name', 'elsewhere')->call('save');
    expect($form->get('refusedAt'))->toBe('formError');

    $form->set('form.name', 'free name')->call('save');
    expect($form->get('refusedAt'))->toBeNull();
});
