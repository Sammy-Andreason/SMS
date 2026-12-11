{{--
    Events (website plan W7): the demo's calendar page. The calendar is an empty shell, `hidden`, that main.js fills
    from the rows and shows (N8 change 3); with JavaScript off the list of upcoming events and the past events are the
    page. $upcoming (published events not yet over, the earliest first), $past (published events over, the latest
    first, with their public photos), $text (the page's text, W9): its head, the past events' heading and line, and its
    title and description; a box left blank shows the fixed text.
--}}
@extends('website::public.layout')

@section('nav', 'events')
@section('title', filled($text->text('seo.title')) ? $text->text('seo.title') : __('website.public.events.title').' | '.$site->school->name)
@if (filled($text->text('seo.description')))
@section('description', $text->text('seo.description'))
@endif

@section('main')
<section class="page-head">
  <div class="container">
    <span class="eyebrow">{{ filled($text->text('head.eyebrow')) ? $text->text('head.eyebrow') : __('website.public.events.eyebrow') }}</span>
    <h1>{{ filled($text->text('head.title')) ? $text->text('head.title') : __('website.public.events.heading') }}</h1>
    @if (filled($text->text('head.sub')))
    <p class="page-sub">{{ $text->text('head.sub') }}</p>
    @else
    <p class="page-sub">{{ __('website.public.events.sub') }} <a href="{{ $urls->to('news') }}">{{ __('website.public.nav.news') }}</a>.</p>
    @endif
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
    <div class="section-head"><h2>{{ filled($text->text('past.heading')) ? $text->text('past.heading') : __('website.public.events.past') }}</h2><p>{{ filled($text->text('past.line')) ? $text->text('past.line') : __('website.public.events.past_line') }}</p></div>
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
