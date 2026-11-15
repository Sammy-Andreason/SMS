@props(['name' => null, 'label', 'accept' => null, 'hint' => null, 'required' => false, 'full' => false])
{{--
    A file input in its frame: <x-ui::field.upload wire:model="photo" label="..." accept="image/*,application/pdf" />
    (or name="photo", as the other kit fields). The screen uses WithFileUploads and holds a TemporaryUploadedFile;
    its Action stores it with FileStore::putUpload(). A chosen photo is previewed; any other file is shown by its
    name. $accept defaults to the types FileStore accepts (config files.allowed); the browser's filter is only a
    convenience, FileStore sniffs the bytes.
--}}
@php
    $name ??= $attributes->wire('model')->value();
    $field = \App\Platform\Ui\FieldId::of($name, $hint, $errors);
    $accept ??= implode(',', array_keys((array) config('files.allowed')));
    $chosen = data_get(\Livewire\Livewire::current(), $name);
    $chosen = $chosen instanceof \Livewire\Features\SupportFileUploads\TemporaryUploadedFile ? $chosen : null;
    // Only the raster types FileStore accepts are previewed (Livewire would also preview an SVG).
    $preview = $chosen !== null && in_array($chosen->getMimeType(), ['image/jpeg', 'image/png', 'image/webp'], true) && $chosen->isPreviewable()
        ? $chosen->temporaryUrl()
        : null;
@endphp
<x-ui::field.frame :name="$name" :label="$label" :hint="$hint" :required="$required" :full="$full" :field="$field">
    <input type="file" id="{{ $field->id }}" class="ui-input" wire:model="{{ $name }}" accept="{{ $accept }}"
        @required($required)
        @if ($field->invalid) aria-invalid="true" @endif
        @if ($field->describedBy !== null) aria-describedby="{{ $field->describedBy }}" @endif
        {{ $attributes->whereDoesntStartWith('wire:model') }}>
    <span class="ui-hint" wire:loading wire:target="{{ $name }}">{{ __('ui.upload.uploading') }}</span>
    @if ($preview !== null)
        <img src="{{ $preview }}" alt="{{ __('ui.upload.preview', ['name' => $chosen?->getClientOriginalName()]) }}" class="mt-1 max-h-40 w-auto rounded-ui border border-line object-contain">
    @elseif ($chosen !== null)
        <span class="ui-hint">{{ $chosen->getClientOriginalName() }}</span>
    @endif
</x-ui::field.frame>
