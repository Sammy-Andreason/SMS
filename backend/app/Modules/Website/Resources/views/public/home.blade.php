{{--
    The home page (website plan W9, Demo to views), in the demo's sections and classes: the hero (its photo under the
    demo's gradient, the gradient alone without one), the four numbers, the quotes carousel, "Why", the three
    Academies cards, the next events and the latest news, the gallery's covers, and the closing band (its button
    fixed to the enquiry form). $home (the page's text: published, or the draft in the staff preview), $upcoming (the
    next three events), $posts (the latest three), $covers (the first three albums' covers). A section with nothing
    in it is left out; an empty photo is left out on the site and striped in the preview.
--}}
@extends('website::public.layout')

@php
    $title = filled($home->text('seo.title')) ? $home->text('seo.title') : null;
    $description = filled($home->text('seo.description')) ? $home->text('seo.description') : null;
    $heroPhoto = $urls->photo($home->photo('hero.photo'), 1600);
    $buttons = array_filter([
        'btn btn--white' => [$home->text('hero.primary.label'), $urls->target($home->text('hero.primary.target'))],
        'btn btn--ghost' => [$home->text('hero.secondary.label'), $urls->target($home->text('hero.secondary.target'))],
    ], fn (array $button): bool => filled($button[0]) && $button[1] !== null);
    $stats = $home->items('stats');
    $quotes = $home->items('quotes');
    $points = $home->items('why.points');
    $cards = $home->items('academies.cards');
@endphp

@section('nav', 'home')
@if ($title !== null)
@section('title', $title)
@endif
@if ($description !== null)
@section('description', $description)
@endif
@section('og')
<x-site::og :title="$title ?? $site->school->name" :description="$description ?? ($title ?? $site->school->name)" :url="$urls->absolute('home')" :image="$heroPhoto" />
@endsection

@section('main')
@if ($home->filled('hero.photo', 'hero.eyebrow', 'hero.headline', 'hero.subline') || $buttons !== [])
<section class="hero" aria-label="{{ __('website.public.home.hero') }}" style="background-image: linear-gradient(rgba(2,140,190,.45), rgba(3,198,246,.55))@if ($heroPhoto !== null), url('{{ $heroPhoto }}')@endif">
  <div class="container hero-inner">
    @if ($home->filled('hero.eyebrow'))
    <span class="eyebrow eyebrow--light">{{ $home->text('hero.eyebrow') }}</span>
    @endif
    @if ($home->filled('hero.headline'))
    <h1><x-site::lines :text="$home->text('hero.headline')" /></h1>
    @endif
    @if ($home->filled('hero.subline'))
    <p class="lede"><x-site::lines :text="$home->text('hero.subline')" /></p>
    @endif
    @if ($buttons !== [])
    <div class="hero-actions">
      @foreach ($buttons as $class => [$label, $href])
      <a class="{{ $class }}" href="{{ $href }}">{{ $label }}</a>
      @endforeach
    </div>
    @endif
  </div>
</section>
@endif

@if ($stats !== [])
<section class="stats" aria-label="{{ __('website.public.home.stats') }}">
  <div class="container stats-row">
    @foreach ($stats as $stat)
    <div class="stat"><b>{{ $stat->text('value') }}</b><span>{{ $stat->text('label') }}</span></div>
    @endforeach
  </div>
</section>
@endif

@if ($quotes !== [])
<section class="section section--tint">
  {{-- The carousel only for two quotes or more: main.js leaves a lone quote alone, which the carousel's CSS would hide. --}}
  @if (count($quotes) > 1)
  <div class="container quotes" data-carousel>
  @else
  <div class="container quotes">
  @endif
    @foreach ($quotes as $quote)
    <blockquote class="quote">
      @if ($quote->filled('text'))
      <p><x-site::lines :text="$quote->text('text')" /></p>
      @endif
      <x-site::photo :photo="$urls->photo($quote->photo('portrait'), 480)" :label="filled($quote->alt('portrait')) ? $quote->alt('portrait') : $quote->text('name')" class="quote-portrait" round :preview="$site->preview" />
      @if ($quote->filled('name', 'title'))
      <cite>{{ $quote->text('name') }} @if ($quote->filled('title'))<small>{{ $quote->text('title') }}</small>@endif</cite>
      @endif
    </blockquote>
    @endforeach
    @if (count($quotes) > 1)
    <div class="dots" role="group" aria-label="{{ __('website.public.home.choose_quote') }}"></div>
    @endif
  </div>
</section>
@endif

@if ($home->filled('why.photo', 'why.eyebrow', 'why.heading', 'why.text') || $points !== [])
<section class="section">
  <div class="container split reveal">
    <x-site::photo :photo="$urls->photo($home->photo('why.photo'), 960)" :label="filled($home->alt('why.photo')) ? $home->alt('why.photo') : $home->text('why.heading')" :preview="$site->preview" />
    <div>
      @if ($home->filled('why.eyebrow'))
      <span class="eyebrow">{{ $home->text('why.eyebrow') }}</span>
      @endif
      @if ($home->filled('why.heading'))
      <h2>{{ $home->text('why.heading') }}</h2>
      @endif
      @if ($home->filled('why.text'))
      <p><x-site::lines :text="$home->text('why.text')" /></p>
      @endif
      @if ($points !== [])
      <ul class="points">
        @foreach ($points as $point)
        <li>@if ($point->filled('label'))<b>{{ $point->text('label') }}</b>{{ $point->filled('text') ? ': ' : '' }}@endif{{ $point->text('text') }}</li>
        @endforeach
      </ul>
      @endif
    </div>
  </div>
</section>
@endif

@if ($home->filled('academies.heading', 'academies.line') || $cards !== [])
<section class="section section--tint">
  <div class="container">
    @if ($home->filled('academies.heading', 'academies.line'))
    <div class="section-head">
      @if ($home->filled('academies.heading'))
      <h2>{{ $home->text('academies.heading') }}</h2>
      @endif
      @if ($home->filled('academies.line'))
      <p>{{ $home->text('academies.line') }}</p>
      @endif
    </div>
    @endif
    @if ($cards !== [])
    <div class="cards reveal">
      @foreach ($cards as $card)
      <a class="card" href="{{ $urls->target('academies') }}">
        <x-site::photo :photo="$urls->photo($card->photo('photo'), 960)" :label="filled($card->alt('photo')) ? $card->alt('photo') : $card->text('title')" :preview="$site->preview" />
        <div class="card-body"><h3>{{ $card->text('title') }}</h3><p>{{ $card->text('line') }}</p><span class="more-link" aria-hidden="true">{{ __('website.public.home.explore') }}</span></div>
      </a>
      @endforeach
    </div>
    @endif
  </div>
</section>
@endif

@if ($upcoming->isNotEmpty() || $posts->isNotEmpty())
<section class="section">
  <div class="container news-events reveal">
    <div>
      <h2>{{ __('website.public.home.events') }}</h2>
      @if ($upcoming->isNotEmpty())
      <ul class="events">
        @foreach ($upcoming as $event)
        <x-site::event-row :event="$event" :urls="$urls" :chip="false" />
        @endforeach
      </ul>
      @else
      <p>{{ __('website.public.events.none') }}</p>
      @endif
      <a class="more-link" href="{{ $urls->to('events') }}">{{ __('website.public.home.all_events') }}</a>
    </div>
    <div>
      <h2>{{ __('website.public.home.news') }}</h2>
      <div class="news-list">
        @forelse ($posts as $post)
        <x-site::news-row :post="$post" :urls="$urls" />
        @empty
        <p>{{ __('website.public.news.none') }}</p>
        @endforelse
      </div>
      <a class="more-link" href="{{ $urls->to('news') }}">{{ __('website.public.home.all_news') }}</a>
    </div>
  </div>
</section>
@endif

@if ($covers->isNotEmpty())
<section class="section section--tint">
  <div class="container">
    <div class="section-head"><h2>{{ __('website.public.home.gallery', ['school' => $site->school->name]) }}</h2></div>
    <div class="mosaic reveal">
      @foreach ($covers as $cover)
      <x-site::photo :photo="$urls->photo($cover, 960)" :label="$cover->alt" />
      @endforeach
      <a class="mosaic-more" href="{{ $urls->to('gallery') }}">{{ __('website.public.home.view_gallery') }}</a>
    </div>
  </div>
</section>
@endif

@if ($home->filled('cta.line'))
<section class="cta-band">
  <div class="container">
    <h2>{{ $home->text('cta.line') }}</h2>
    @if ($home->filled('cta.button'))
    <a class="btn btn--white" href="{{ $urls->target('enquiry') }}">{{ $home->text('cta.button') }}</a>
    @endif
  </div>
</section>
@endif
@endsection
