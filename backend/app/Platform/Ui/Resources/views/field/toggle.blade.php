@props(['name', 'label', 'hint' => null, 'full' => false])
@php($field = \App\Platform\Ui\FieldId::of($name, $hint, $errors))
<x-ui::field.frame :name="$name" :hint="$hint" :full="$full" :field="$field">
    <label class="flex items-center gap-2 text-[13px] font-medium text-ink" for="{{ $field->id }}">
        <input type="checkbox" id="{{ $field->id }}" class="size-4 accent-accent" wire:model="{{ $name }}"
            @if ($field->invalid) aria-invalid="true" @endif
            @if ($field->describedBy !== null) aria-describedby="{{ $field->describedBy }}" @endif
            {{ $attributes }}>
        {{ $label }}
    </label>
</x-ui::field.frame>
