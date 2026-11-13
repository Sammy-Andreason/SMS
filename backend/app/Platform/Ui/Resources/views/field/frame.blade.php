@props(['name', 'label', 'hint' => null, 'required' => false, 'full' => false])
{{-- The label, hint and error around one field. Used by the field components; not a field itself. --}}
@php($id = \Illuminate\Support\Str::slug(str_replace(['.', '[', ']'], '-', $name)))
<div @class(['flex flex-col gap-1', 'md:col-span-2' => $full])>
    <label class="ui-label" for="{{ $id }}">
        <span>{{ $label }} @if ($required)<span class="text-bad" aria-hidden="true">*</span>@endif</span>
    </label>
    {{ $slot }}
    @if ($hint)
        <span id="{{ $id }}-hint" class="ui-hint">{{ $hint }}</span>
    @endif
    @error($name)
        <span id="{{ $id }}-error" class="ui-error">{{ $message }}</span>
    @enderror
</div>
