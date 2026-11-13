@props(['name', 'label', 'options' => [], 'hint' => null, 'required' => false, 'full' => false, 'placeholder' => null, 'live' => false])
{{--
    $options: value => label (already translated). The first option is $placeholder ("Choose…" by default), or none
    with :placeholder="false". With live, each change goes to the server at once (wire:model.live).
--}}
@php($field = \App\Platform\Ui\FieldId::of($name, $hint, $errors))
<x-ui::field.frame :name="$name" :label="$label" :hint="$hint" :required="$required" :full="$full" :field="$field">
    <select id="{{ $field->id }}" class="ui-input" @if ($live) wire:model.live="{{ $name }}" @else wire:model="{{ $name }}" @endif @required($required)
        @if ($field->invalid) aria-invalid="true" @endif
        @if ($field->describedBy !== null) aria-describedby="{{ $field->describedBy }}" @endif
        {{ $attributes }}>
        @if ($placeholder !== false)
            <option value="">{{ $placeholder ?? __('ui.form.choose') }}</option>
        @endif
        @foreach ($options as $value => $optionLabel)
            <option value="{{ $value }}">{{ $optionLabel }}</option>
        @endforeach
    </select>
</x-ui::field.frame>
