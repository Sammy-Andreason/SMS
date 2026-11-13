@props(['name', 'label', 'type' => 'text', 'hint' => null, 'required' => false, 'full' => false])
{{-- One text-like input (text, email, date, tel) in its frame. The field.text/email/date/phone wrappers set the type. --}}
@php($field = \App\Platform\Ui\FieldId::of($name, $hint, $errors))
<x-ui::field.frame :name="$name" :label="$label" :hint="$hint" :required="$required" :full="$full" :field="$field">
    <input type="{{ $type }}" id="{{ $field->id }}" class="ui-input" wire:model="{{ $name }}"
        @required($required)
        @if ($field->invalid) aria-invalid="true" @endif
        @if ($field->describedBy !== null) aria-describedby="{{ $field->describedBy }}" @endif
        {{ $attributes }}>
</x-ui::field.frame>
