<?php

declare(strict_types=1);

namespace Tests\Fixtures\Livewire;

use App\Platform\Ui\Forms\HandlesFieldErrors;
use Livewire\Component;
use Tests\Fixtures\Actions\RenameFixtureThing;
use Tests\Fixtures\Livewire\Forms\FixtureThingForm;

/** A kit form with every field component, saving through an Action that may throw a FieldError. */
class FixtureForm extends Component
{
    use HandlesFieldErrors;

    public FixtureThingForm $form;

    /** Where the last save's refusal went (HandlesFieldErrors::$refusedField), for the kit test. */
    public ?string $refusedAt = null;

    public function save(): void
    {
        $this->validate();

        $this->handleFieldErrors(fn () => app(RenameFixtureThing::class)->handle($this->form->name), 'form.');
        $this->refusedAt = $this->refusedField;
    }

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                <x-ui::form submit="save">
                    <x-ui::field.text name="form.name" label="Name" hint="At least three letters" />
                    <x-ui::field.phone name="form.phone" label="Phone" />
                    <x-ui::field.email name="form.email" label="Email" />
                    <x-ui::field.date name="form.joined" label="Joined" />
                    <x-ui::field.select name="form.kind" label="Kind" :options="['a' => 'Kind A', 'b' => 'Kind B']" />
                    <x-ui::field.multiselect name="form.tags" label="Tags" :options="['x' => 'Tag X', 'y' => 'Tag Y']" />
                    <x-ui::field.toggle name="form.active" label="Active" />
                    <x-ui::field.textarea name="form.notes" label="Notes" />
                </x-ui::form>
            </div>
            BLADE;
    }
}
