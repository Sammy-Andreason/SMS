{{--
    One event's page (website plan W7, N17), in the demo's article markup: the page head (its type, title, chip, days,
    time and place), the cover photo (the cover, else the first by position), the short note, the write-up through the
    safe text, the album of its photos with the lightbox, and the link back to the calendar. Its title, description and
    Open Graph tags (the cover's 1600 copy, else the home page's hero's, $heroPhoto). $event (WebsiteEvent, its photos loaded cover first: only the public ones
    on the site, all of them in the preview).
--}}
@extends('website::public.layout')

@php
    $cover = $event->photos->first();
    $description = filled($event->note) ? $event->note : $event->title.', '.$event->days(withYear: true);
    $details = array_filter([$event->time() ?? __('website.public.events.all_day'), $event->place]);
@endphp

@section('nav', 'events')
@section('title', $event->title.' | '.$site->school->name)
@section('description', $description)
@section('og')
<x-site::og :title="$event->title" :description="$description" type="article" :url="$urls->absolute('events.show', ['slug' => $event->slug])" :image="$urls->photo($cover, 1600) ?? $urls->photo($heroPhoto ?? null, 1600)" />
@endsection

@section('main')
<section class="page-head">
  <div class="container">
    <span class="eyebrow">{{ $event->type->label() }}</span>
    <h1>{{ $event->title }}</h1>
    <p class="page-sub"><span class="{{ $event->type->chipClass() }}">{{ $event->type->label() }}</span> &nbsp; <time datetime="{{ $event->starts_on->toDateString() }}">{{ $event->days(withYear: true) }}</time> &middot; {{ implode(' · ', $details) }}</p>
  </div>
</section>

<article class="section">
  <div class="container article-body">
    <x-site::photo :photo="$urls->photo($cover, 960)" :label="$cover->alt ?? $event->title" :preview="$site->preview" />
    @if (filled($event->note))
    <p>{{ $event->note }}</p>
    @endif
    @if (filled($event->write_up_html))
    <x-site::safe-text :html="$event->write_up_html" :urls="$urls" />
    @endif
    <x-site::event-photos :event="$event" :urls="$urls" />
    <a class="more-link" href="{{ $urls->to('events') }}">{{ __('website.public.events.back') }}</a>
  </div>
</article>

<x-site::lightbox :alt="__('website.public.events.photo_alt')" />
@endsection
