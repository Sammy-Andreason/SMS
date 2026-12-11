{{--
    One upcoming event in the demo's list (`.event-row`), as main.js's calendar reads it: data-date its first day,
    data-end its last day only when it runs over several, data-type its type (the calendar's dot). The badge shows the
    first day; the line under the title its place, its days when several ("20–22 Nov"), and its time or "All day". The
    title links to the event's page, and its type chip follows unless $chip is false (the home column, as the demo's
    home rows have none). $event (WebsiteEvent), $urls (SiteUrls).
--}}
@props(['event', 'urls', 'chip' => true])
@php
    $line = array_filter([$event->place, $event->spansDays() ? $event->days() : null, $event->time() ?? __('website.public.events.all_day')]);
@endphp
<li class="event-row" data-date="{{ $event->starts_on->toDateString() }}"@if ($event->spansDays()) data-end="{{ $event->lastDay()->toDateString() }}"@endif data-type="{{ $event->type->value }}"><time class="date-badge" datetime="{{ $event->starts_on->toDateString() }}"><b>{{ $event->starts_on->format('d') }}</b>{{ $event->starts_on->format('M') }}</time><div><strong><a href="{{ $urls->to('events.show', ['slug' => $event->slug]) }}">{{ $event->title }}</a></strong><small>{{ implode(' · ', $line) }}</small></div>@if ($chip)<span class="{{ $event->type->chipClass() }}">{{ $event->type->label() }}</span>@endif</li>
