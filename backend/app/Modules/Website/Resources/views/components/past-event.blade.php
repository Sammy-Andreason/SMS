{{--
    One past event in the demo's past-events grid (`.past-event`): its photos (the album, cover first), its first day
    (its days when several) and type chip, its title (a link to its page), and its write-up, else its short note. It
    carries data-date, data-end (several days only) and data-type as the upcoming rows do, for the calendar. $event
    (WebsiteEvent, its public photos loaded), $urls (SiteUrls).
--}}
@props(['event', 'urls'])
<article class="past-event" data-date="{{ $event->starts_on->toDateString() }}"@if ($event->spansDays()) data-end="{{ $event->lastDay()->toDateString() }}"@endif data-type="{{ $event->type->value }}">
  <x-site::event-photos :event="$event" :urls="$urls" />
  <div class="past-body">
    <p class="past-meta"><time datetime="{{ $event->starts_on->toDateString() }}">{{ $event->days(withYear: true) }}</time><span class="{{ $event->type->chipClass() }}">{{ $event->type->label() }}</span></p>
    <h3><a href="{{ $urls->to('events.show', ['slug' => $event->slug]) }}">{{ $event->title }}</a></h3>
    @if (filled($event->write_up_html))
    <x-site::safe-text :html="$event->write_up_html" :urls="$urls" />
    @elseif (filled($event->note))
    <p>{{ $event->note }}</p>
    @endif
  </div>
</article>
