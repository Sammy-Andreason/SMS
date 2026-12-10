@props(['name', 'label', 'options' => [], 'hint' => null, 'columns' => false, 'locked' => [], 'live' => false])
{{--
    A group of checkboxes binding one list: $options value => label (already translated). With columns, the boxes
    sit in a grid (several per row on wider screens); otherwise they wrap in a line. When the list is invalid the
    boxes say so (a fieldset's group role does not take aria-invalid); the fieldset points at the error. $locked
    values show checked and disabled, and are not bound (the Action keeps them whatever is sent). With live, each
    tick is sent at once (wire:model.live).
--}}
@php($field = \App\Platform\Ui\FieldId::of($name, $hint, $errors))
@php($lockedSet = array_flip($locked))
<fieldset {{ $attributes->only('wire:key') }} class="flex flex-col gap-2 md:col-span-2"
    @if ($field->describedBy !== null) aria-describedby="{{ $field->describedBy }}" @endif>
    <legend class="ui-label mb-1">{{ $label }}</legend>
    <div @class(['grid gap-2 sm:grid-cols-2 lg:grid-cols-3' => $columns, 'flex flex-wrap gap-x-5 gap-y-2' => ! $columns])>
        @foreach ($options as $value => $optionLabel)
            <label class="flex items-center gap-2 text-[13.5px]" wire:key="{{ $field->id }}-{{ $value }}">
                @if (isset($lockedSet[$value]))
                    <input type="checkbox" class="size-4 accent-accent" value="{{ $value }}" checked disabled>
                @elseif ($live)
                    <input type="checkbox" class="size-4 accent-accent" value="{{ $value }}" wire:model.live="{{ $name }}" @if ($field->invalid) aria-invalid="true" @endif>
                @else
                    <input type="checkbox" class="size-4 accent-accent" value="{{ $value }}" wire:model="{{ $name }}" @if ($field->invalid) aria-invalid="true" @endif>
                @endif
                {{ $optionLabel }}
            </label>
        @endforeach
    </div>
    @if ($hint)
        <span id="{{ $field->id }}-hint" class="ui-hint">{{ $hint }}</span>
    @endif
    @error($name)
        <span id="{{ $field->id }}-error" class="ui-error" role="alert">{{ $message }}</span>
    @enderror
</fieldset>
