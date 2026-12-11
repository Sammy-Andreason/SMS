{{--
    One gallery album in the demo's markup (`.album`): its name with "N photos", and its photos as `.album-item` links
    to their large copy, which main.js opens in the lightbox (with JavaScript off the link opens the photo itself).
    Each link is labelled "Album: photo n of N." with the photo's caption, else its alt text, unless that only repeats
    the album's name (main.js gives the label to the lightbox image as its alt), and carries that text as its title. Photos with no address yet (copies not
    written) are left out, and with none left so is the album. $album (WebsiteAlbum, its photos loaded in order),
    $urls (SiteUrls).
--}}
@props(['album', 'urls'])
@php
    $shown = $album->photos
        ->map(fn ($photo) => ['large' => $urls->photo($photo, 1600), 'small' => $urls->photo($photo, 480), 'text' => filled($photo->caption) ? $photo->caption : $photo->alt])
        ->filter(fn (array $photo): bool => $photo['large'] !== null && $photo['small'] !== null)
        ->values();
@endphp
@if ($shown->isNotEmpty())
<div class="album reveal" id="album-{{ $album->id }}">
  <h2>{{ $album->name }} <small>{{ trans_choice('website.public.gallery.photos', $shown->count(), ['count' => $shown->count()]) }}</small></h2>
  <div class="album-grid">
    @foreach ($shown as $index => $photo)
    @php($label = ['album' => $album->name, 'n' => $index + 1, 'count' => $shown->count(), 'text' => $photo['text']])
    <a class="album-item" href="{{ $photo['large'] }}" aria-label="{{ mb_strtolower(trim($photo['text'])) === mb_strtolower(trim($album->name)) ? __('website.public.gallery.photo_label_plain', $label) : __('website.public.gallery.photo_label', $label) }}" title="{{ $photo['text'] }}"><span class="photo has-img" style="background-image:url('{{ $photo['small'] }}')"></span></a>
    @endforeach
  </div>
</div>
@endif
