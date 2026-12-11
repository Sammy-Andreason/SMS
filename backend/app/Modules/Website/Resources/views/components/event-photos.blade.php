{{--
    An event's photos in the demo's past-event album markup (`.past-photos`): the first (the cover, else the first by
    position: the caller's order) as `.past-cover`, each a link to its large copy that main.js opens in the lightbox
    (with JavaScript off, the link opens the photo itself). Photos with no address yet (copies not written) are left
    out, and with none left so is the block. $event (WebsiteEvent, its photos loaded in order), $urls (SiteUrls).
--}}
@props(['event', 'urls'])
@php
    $shown = $event->photos
        ->map(fn ($photo) => ['large' => $urls->photo($photo, 1600), 'small' => $urls->photo($photo, 480)])
        ->filter(fn (array $photo): bool => $photo['large'] !== null && $photo['small'] !== null)
        ->values();
@endphp
@if ($shown->isNotEmpty())
<div class="past-photos">
  @foreach ($shown as $index => $photo)
  <a @class(['album-item', 'past-cover' => $index === 0]) href="{{ $photo['large'] }}" aria-label="{{ __('website.public.events.photo_label', ['title' => $event->title, 'n' => $index + 1, 'count' => $shown->count()]) }}"><span class="photo has-img" style="background-image:url('{{ $photo['small'] }}')"></span></a>
  @endforeach
</div>
@endif
