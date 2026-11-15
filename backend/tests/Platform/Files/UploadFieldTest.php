<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\Fixtures\Livewire\FixtureUploadForm;

it('shows a preview of an uploaded image', function (): void {
    $form = Livewire::test(FixtureUploadForm::class)
        ->set('photo', UploadedFile::fake()->image('class-photo.jpg', 40, 30));

    $html = $form->html();
    expect($html)->toMatch('/<img [^>]*src="[^"]*livewire[^"]*preview-file[^"]*"/')
        ->toContain('alt="'.e(__('ui.upload.preview', ['name' => 'class-photo.jpg'])).'"');
});

it('shows a PDF by its name, with no preview', function (): void {
    $html = Livewire::test(FixtureUploadForm::class)
        ->set('slip', UploadedFile::fake()->create('slip.pdf', 10, 'application/pdf'))
        ->html();

    expect($html)->toContain('slip.pdf');
    expect($html)->not->toContain('<img');
});

it('renders a file input bound with wire:model, with its label, hint and accepted types', function (): void {
    $html = Livewire::test(FixtureUploadForm::class)->html();

    expect($html)->toContain('type="file"')
        ->toContain('wire:model="photo"')
        ->toContain('wire:model="slip"')
        ->toContain('id="photo"')
        ->toContain('for="photo"')
        ->toContain('accept="image/*,application/pdf"')
        ->toContain('aria-describedby="photo-hint"')
        // With no accept given, the field accepts what FileStore does.
        ->toContain('accept="image/jpeg,image/png,image/webp,application/pdf"');
    expect(substr_count($html, 'wire:model="photo"'))->toBe(1);
});
