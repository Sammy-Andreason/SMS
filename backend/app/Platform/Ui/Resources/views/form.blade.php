@props(['submit', 'submitLabel' => null])
{{--
    A form calling the component's $submit method, with a sticky submit bar. Fields go in the slot. After a save
    that was refused (HandlesFieldErrors sends `ui-form-invalid`), focus moves to the first invalid field; an error
    that belongs to no field of the form (`formError`) shows above the submit bar.
--}}
<form wire:submit="{{ $submit }}" {{ $attributes->class('flex flex-col gap-4') }} novalidate
    x-data x-on:ui-form-invalid.window="$nextTick(() => $el.querySelector('[aria-invalid=true]')?.focus())">
    <div class="grid grid-cols-[minmax(0,1fr)] gap-x-3 gap-y-3.5 md:grid-cols-2">
        {{ $slot }}
    </div>
    @error('formError')
        <p class="ui-note ui-note-bad m-0" role="alert">{{ $message }}</p>
    @enderror
    <div class="sticky bottom-0 -mx-1 flex justify-end gap-2 border-t border-line bg-surface px-1 py-3">
        @isset($secondary)
            {{ $secondary }}
        @endisset
        <button type="submit" class="ui-btn ui-btn-primary" wire:loading.attr="disabled" wire:target="{{ $submit }}">
            {{ $submitLabel ?? __('ui.form.save') }}
        </button>
    </div>
</form>
