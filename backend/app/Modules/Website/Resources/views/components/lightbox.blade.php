{{--
    The demo's photo viewer (`dialog.lightbox`), opened by main.js on a click of an `.album-item` link (with JavaScript
    off the link opens the photo itself). $alt is the image's text until main.js sets the clicked photo's.
--}}
@props(['alt'])
<dialog class="lightbox" id="lightbox" aria-label="{{ __('website.public.lightbox.label') }}">
  <button class="lightbox-close" aria-label="{{ __('website.public.lightbox.close') }}">×</button>
  <img alt="{{ $alt }}">
</dialog>
