{{--
    About (website plan W10, Demo to views), in the demo's sections and classes: the page head, the story split, the
    principal's welcome, Our People (each group with a named person, PublicSite::peopleGroups) and the closing band, its
    button fixed to Contact. $about (the page's text: published, or the draft in the staff preview), $groups. A section
    with nothing in it is left out; an empty photo is left out on the site and striped in the preview.
--}}
@extends('website::public.layout')

@php
    $title = filled($about->text('head.title')) ? $about->text('head.title') : __('website.pages.name.about');
@endphp

@section('nav', 'about')
@section('title', filled($about->text('seo.title')) ? $about->text('seo.title') : __('website.pages.name.about').' | '.$site->school->name)
@if (filled($about->text('seo.description')))
@section('description', $about->text('seo.description'))
@endif

@section('main')
<x-site::page-head :eyebrow="$about->text('head.eyebrow')" :title="$title" :sub="$about->text('head.sub')" />

@if ($about->filled('story.photo', 'story.eyebrow', 'story.heading', 'story.text'))
<section class="section">
  <div class="container split reveal">
    <x-site::photo :photo="$urls->photo($about->photo('story.photo'), 960)" :label="filled($about->alt('story.photo')) ? $about->alt('story.photo') : $about->text('story.heading')" :preview="$site->preview" />
    <div>
      @if ($about->filled('story.eyebrow'))
      <span class="eyebrow">{{ $about->text('story.eyebrow') }}</span>
      @endif
      @if ($about->filled('story.heading'))
      <h2>{{ $about->text('story.heading') }}</h2>
      @endif
      <x-site::safe-text :html="$about->html('story.text')" :urls="$urls" />
    </div>
  </div>
</section>
@endif

@if ($about->filled('welcome.photo', 'welcome.quote', 'welcome.message', 'welcome.name', 'welcome.title'))
<section class="section section--tint">
  <div class="container welcome reveal">
    <x-site::photo :photo="$urls->photo($about->photo('welcome.photo'), 960)" :label="filled($about->alt('welcome.photo')) ? $about->alt('welcome.photo') : $about->text('welcome.name')" class="photo--portrait" :preview="$site->preview" />
    <div>
      <span class="eyebrow">{{ __('website.public.about.welcome') }}</span>
      @if ($about->filled('welcome.quote'))
      <h2><x-site::lines :text="$about->text('welcome.quote')" /></h2>
      @endif
      <x-site::safe-text :html="$about->html('welcome.message')" :urls="$urls" />
      @if ($about->filled('welcome.name', 'welcome.title'))
      <p class="welcome-sign"><strong>{{ $about->text('welcome.name') }}</strong>@if ($about->filled('welcome.title'))<br><small>{{ $about->text('welcome.title') }}</small>@endif</p>
      @endif
    </div>
  </div>
</section>
@endif

@if ($groups->isNotEmpty())
<section class="section">
  <div class="container">
    @if ($about->filled('people.heading', 'people.line'))
    <div class="section-head">
      @if ($about->filled('people.heading'))
      <h2>{{ $about->text('people.heading') }}</h2>
      @endif
      @if ($about->filled('people.line'))
      <p>{{ $about->text('people.line') }}</p>
      @endif
    </div>
    @endif
    @foreach ($groups as $group)
    <div class="people-group reveal">
      <h3 class="people-group-head">{{ $group->name }}</h3>
      <div class="people-grid">
        @foreach ($group->people as $person)
        <x-site::person :person="$person" :urls="$urls" :preview="$site->preview" />
        @endforeach
      </div>
    </div>
    @endforeach
  </div>
</section>
@endif

@if ($about->filled('cta.line'))
<section class="cta-band">
  <div class="container">
    <h2>{{ $about->text('cta.line') }}</h2>
    @if ($about->filled('cta.button'))
    <a class="btn btn--white" href="{{ $urls->target('contact') }}">{{ $about->text('cta.button') }}</a>
    @endif
  </div>
</section>
@endif
@endsection
