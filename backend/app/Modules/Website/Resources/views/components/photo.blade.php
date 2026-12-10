{{--
    The demo's `.photo` block. A real photo ($photo, its address) renders as the block's background with class
    `has-img` and no `data-label` (the demo's `.photo::after` label pill would otherwise show with JavaScript off). With
    no photo it is left out on the public site; the staff preview ($preview) shows the striped placeholder with its
    `data-label` and no background. $width sizes the block (in pixels) where the demo gives it one; $round makes it
    the demo's round portrait; $label is the photo's description (aria-label) and the placeholder's pill.
--}}
@props(['photo' => null, 'width' => null, 'label' => '', 'class' => '', 'round' => false, 'preview' => false])
@php
    $classes = trim('photo'.($round ? ' photo--round' : '').' '.$class);
    $size = $width !== null ? 'width:'.(int) $width.'px;' : '';
@endphp
@if (filled($photo))
<div class="{{ $classes }} has-img" role="img" aria-label="{{ $label }}" style="{{ $size }}background-image:url('{{ $photo }}')"></div>
@elseif ($preview)
<div class="{{ $classes }}" data-label="{{ $label }}" @if ($size !== '') style="{{ $size }}" @endif></div>
@endif
