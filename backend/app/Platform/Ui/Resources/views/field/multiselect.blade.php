@props(['name', 'label', 'options' => [], 'hint' => null, 'required' => false, 'full' => false])
{{-- $options: value => label (already translated). Binds a list. --}}
@php($field = \App\Platform\Ui\FieldId::of($name, $hint, $errors))
<x-ui::field.frame :name="$name" :label="$label" :hint="$hint" :required="$required" :full="$full" :field="$field">
    <select id="{{ $field->id }}" class="ui-input min-h-24" multiple wire:model="{{ $name }}" @required($required)
        @if ($field->invalid) aria-invalid="true" @endif
        @if ($field->describedBy !== null) aria-describedby="{{ $field->describedBy }}" @endif
        {{ $attributes }}>
        @foreach ($options as $value => $optionLabel)
            <option value="{{ $value }}">{{ $optionLabel }}</option>
        @endforeach
    </select>
</x-ui::field.frame>
