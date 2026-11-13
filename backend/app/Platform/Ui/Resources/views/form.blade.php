@props(['submit', 'submitLabel' => null])
{{-- A form calling the component's $submit method, with a sticky submit bar. Fields go in the slot. --}}
<form wire:submit="{{ $submit }}" {{ $attributes->class('flex flex-col gap-4') }} novalidate>
    <div class="grid gap-x-3 gap-y-3.5 md:grid-cols-2">
        {{ $slot }}
    </div>
    <div class="sticky bottom-0 -mx-1 flex justify-end gap-2 border-t border-line bg-surface px-1 py-3">
        @isset($secondary)
            {{ $secondary }}
        @endisset
        <button type="submit" class="ui-btn ui-btn-primary" wire:loading.attr="disabled" wire:target="{{ $submit }}">
            {{ $submitLabel ?? __('ui.form.save') }}
        </button>
    </div>
</form>
