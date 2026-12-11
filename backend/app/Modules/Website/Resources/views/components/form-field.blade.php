{{--
    One field of a public form (website plan W11, N8), in the demo's markup: `label.field` with its input (or a
    textarea when $rows is given), what was typed refilled after a refusal, and a refused field marked as the demo's
    script marks one (`.invalid`, `aria-invalid="true"`) with the reason in a `.form-note` under it. $form the form's id
    (each field's id is `{form}-{name}`), $label and $placeholder already translated, $maxlength the server's limit.
--}}
@props(['form', 'name', 'label', 'placeholder' => '', 'maxlength', 'rows' => null])
@php
    $id = $form.'-'.$name;
    $error = isset($errors) ? $errors->first($name) : '';
    $old = old($name);
@endphp
<label class="field">{{ $label }}
  @if ($rows !== null)
  <textarea id="{{ $id }}" name="{{ $name }}" rows="{{ $rows }}" required maxlength="{{ $maxlength }}" placeholder="{{ $placeholder }}"@if ($error !== '') class="invalid" aria-invalid="true" aria-describedby="{{ $id }}-error"@endif>{{ is_string($old) ? $old : '' }}</textarea>
  @else
  <input type="text" id="{{ $id }}" name="{{ $name }}" required maxlength="{{ $maxlength }}" placeholder="{{ $placeholder }}" value="{{ is_string($old) ? $old : '' }}"@if ($error !== '') class="invalid" aria-invalid="true" aria-describedby="{{ $id }}-error"@endif>
  @endif
  @if ($error !== '')
  <span class="form-note" id="{{ $id }}-error">{{ $error }}</span>
  @endif
</label>
