@props(['name', 'label', 'hint' => null, 'required' => false, 'full' => false])
{{--
    An amount typed in ngultrum (`14,000` or `14000.50`), after a "Nu." prefix. The component holds it as a string
    and reads it with MoneyInput::toMoney() on save, so a mistyped amount shows its error under this field.
--}}
@php($field = \App\Platform\Ui\FieldId::of($name, $hint, $errors))
<x-ui::field.frame :name="$name" :label="$label" :hint="$hint" :required="$required" :full="$full" :field="$field">
    <div class="flex items-center gap-2">
        <span class="ui-hint" aria-hidden="true">{{ __('ui.money.prefix') }}</span>
        <input type="text" inputmode="decimal" autocomplete="off" id="{{ $field->id }}" class="ui-input text-right tabular-nums" wire:model="{{ $name }}"
            @required($required)
            @if ($field->invalid) aria-invalid="true" @endif
            @if ($field->describedBy !== null) aria-describedby="{{ $field->describedBy }}" @endif
            {{ $attributes }}>
    </div>
</x-ui::field.frame>
