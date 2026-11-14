@props(['name', 'label', 'hint' => null, 'required' => false, 'full' => true, 'rows' => 3])
{{-- A longer text (a few lines) in its frame; across the form's full width unless :full="false". --}}
@php($field = \App\Platform\Ui\FieldId::of($name, $hint, $errors))
<x-ui::field.frame :name="$name" :label="$label" :hint="$hint" :required="$required" :full="$full" :field="$field">
    <textarea id="{{ $field->id }}" rows="{{ $rows }}" wire:model="{{ $name }}"
        @required($required)
        @if ($field->invalid) aria-invalid="true" @endif
        @if ($field->describedBy !== null) aria-describedby="{{ $field->describedBy }}" @endif
        {{ $attributes->merge(['class' => 'ui-input']) }}></textarea>
</x-ui::field.frame>
