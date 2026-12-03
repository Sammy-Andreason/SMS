@props(['name', 'label', 'type' => 'text', 'hint' => null, 'required' => false, 'full' => false, 'prefix' => null, 'inputClass' => '', 'modifier' => ''])
{{--
    One text-like input (text, email, date, tel) in its frame. The field.text/email/date/phone/money wrappers set the
    type. $prefix is shown before the input and hidden from screen readers (the label names the unit); $inputClass is
    added to ui-input; $modifier is wire:model's (`.live.blur`: sent to the server as the field is left).
--}}
@php($field = \App\Platform\Ui\FieldId::of($name, $hint, $errors))
<x-ui::field.frame :name="$name" :label="$label" :hint="$hint" :required="$required" :full="$full" :field="$field">
    @if ($prefix !== null)
        <div class="flex items-center gap-2">
            <span class="ui-hint" aria-hidden="true">{{ $prefix }}</span>
    @endif
    <input type="{{ $type }}" id="{{ $field->id }}" @class(['ui-input', $inputClass => $inputClass !== '']) wire:model{{ $modifier }}="{{ $name }}"
        @required($required)
        @if ($field->invalid) aria-invalid="true" @endif
        @if ($field->describedBy !== null) aria-describedby="{{ $field->describedBy }}" @endif
        {{ $attributes }}>
    @if ($prefix !== null)
        </div>
    @endif
</x-ui::field.frame>
