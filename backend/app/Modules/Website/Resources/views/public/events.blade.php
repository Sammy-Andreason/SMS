{{--
    Events (website plan W7): the demo's calendar page. The calendar is an empty shell, `hidden`, that main.js fills
    from the rows and shows (N8 change 3); with JavaScript off the list of upcoming events and the past events are the
    page. $upcoming (published events not yet over, the earliest first), $past (published events over, the latest
    first, with their public photos). The page head is fixed text until the page text exists (W9).
--}}
@extends('website::public.layout')

@section('nav', 'events')
@section('title', __('website.public.events.title').' | '.$site->school->name)

@section('main')
<section class="page-head">
  <div class="container">
    <span class="eyebrow">{{ __('website.public.events.eyebrow') }}</span>
    <h1>{{ __('website.public.events.heading') }}</h1>
    <p class="page-sub">{{ __('website.public.events.sub') }} <a href="{{ $urls->to('news') }}">{{ __('website.public.nav.news') }}</a>.</p>
  </div>
</section>

<section class="section">
  <div class="container events-page">
    <div class="calendar" data-calendar hidden>
      <div class="cal-head">
        <button type="button" class="cal-nav" data-cal-prev aria-label="{{ __('website.public.events.previous_month') }}">‹</button>
        <h2 class="cal-title" aria-live="polite"></h2>
        <button type="button" class="cal-nav" data-cal-next aria-label="{{ __('website.public.events.next_month') }}">›</button>
      </div>
      <div class="cal-grid"></div>
      <ul class="cal-legend" aria-label="{{ __('website.public.events.legend') }}">
        @foreach (\App\Modules\Website\EventType::cases() as $type)
        <li><i class="dot-{{ $type->value }}"></i>{{ $type->label() }}</li>
        @endforeach
      </ul>
    </div>
    <div>
      <h2 class="events-list-head">{{ __('website.public.events.upcoming') }}</h2>
      <ul class="events events--page" id="event-list">
        @foreach ($upcoming as $event)
        <x-site::event-row :event="$event" :urls="$urls" />
        @endforeach
      </ul>
      @if ($upcoming->isEmpty())
      <p>{{ __('website.public.events.none') }}</p>
      @endif
    </div>
  </div>
</section>

@if ($past->isNotEmpty())
<section class="section section--tint" id="past-events">
  <div class="container">
    <div class="section-head"><h2>{{ __('website.public.events.past') }}</h2><p>{{ __('website.public.events.past_line') }}</p></div>
    <div class="past-grid reveal">
      @foreach ($past as $event)
      <x-site::past-event :event="$event" :urls="$urls" />
      @endforeach
    </div>
  </div>
</section>
@endif

<x-site::lightbox :alt="__('website.public.events.photo_alt')" />
@endsection
