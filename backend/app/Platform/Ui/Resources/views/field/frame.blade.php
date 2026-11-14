@props(['name', 'label' => null, 'hint' => null, 'required' => false, 'full' => false, 'field' => null])
{{--
    The label, hint and error around one field. Used by the field components; not a field itself. $field is the
    field's FieldId (computed here when not given). With no label, the slot brings its own (the toggle's). The
    error is role="alert" in every kit field, so a refused save is announced.
--}}
@php($field ??= \App\Platform\Ui\FieldId::of($name, $hint, $errors))
<div @class(['flex flex-col gap-1', 'md:col-span-2' => $full])>
    @if ($label !== null)
        <label class="ui-label" for="{{ $field->id }}">
            <span>{{ $label }} @if ($required)<span class="text-bad" aria-hidden="true">*</span>@endif</span>
        </label>
    @endif
    {{ $slot }}
    @if ($hint)
        <span id="{{ $field->id }}-hint" class="ui-hint">{{ $hint }}</span>
    @endif
    @error($name)
        <span id="{{ $field->id }}-error" class="ui-error" role="alert">{{ $message }}</span>
    @enderror
</div>
