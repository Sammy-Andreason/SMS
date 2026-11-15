<?php

declare(strict_types=1);

namespace Tests\Fixtures\Livewire;

use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/** A kit form with the upload field, bound the way the brief writes it (wire:model) and the kit's way (name). */
class FixtureUploadForm extends Component
{
    use WithFileUploads;

    public ?TemporaryUploadedFile $photo = null;

    public ?TemporaryUploadedFile $slip = null;

    public function render(): string
    {
        return <<<'BLADE'
            <div>
                <x-ui::form submit="save">
                    <x-ui::field.upload wire:model="photo" label="Photo" accept="image/*,application/pdf" hint="A photo or a PDF" />
                    <x-ui::field.upload name="slip" label="Bank slip" />
                </x-ui::form>
            </div>
            BLADE;
    }
}
