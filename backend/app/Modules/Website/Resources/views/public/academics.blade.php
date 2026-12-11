{{--
    Academics (website plan W10, Demo to views), in the demo's sections and classes: the page head, the four steps of
    Place-Based Education, the curriculum's clusters (one may be the accented one), the Academies cards (`#academies`,
    the home page's cards link here) and the closing band, its button fixed to the gallery. $academics (the page's
    text: published, or the draft in the staff preview). A section with nothing in it is left out.
--}}
@extends('website::public.layout')

@php
    $steps = $academics->items('pbe.steps');
    $clusters = $academics->items('curriculum.clusters');
    $cards = $academics->items('academies.cards');
@endphp

@section('nav', 'academics')
@section('title', filled($academics->text('seo.title')) ? $academics->text('seo.title') : __('website.pages.name.academics').' | '.$site->school->name)
@if (filled($academics->text('seo.description')))
@section('description', $academics->text('seo.description'))
@endif

@section('main')
<x-site::page-head :eyebrow="$academics->text('head.eyebrow')" :title="filled($academics->text('head.title')) ? $academics->text('head.title') : __('website.pages.name.academics')" :sub="$academics->text('head.sub')" />

@if ($academics->filled('pbe.heading', 'pbe.line') || $steps !== [])
<section class="section">
  <div class="container">
    @if ($academics->filled('pbe.heading', 'pbe.line'))
    <div class="section-head">
      @if ($academics->filled('pbe.heading'))
      <h2>{{ $academics->text('pbe.heading') }}</h2>
      @endif
      @if ($academics->filled('pbe.line'))
      <p>{{ $academics->text('pbe.line') }}</p>
      @endif
    </div>
    @endif
    @if ($steps !== [])
    <div class="pbe-strip reveal">
      @foreach ($steps as $step)
      <div class="pbe-step"><span class="step-num">{{ $loop->iteration }}</span><strong>{{ $step->text('title') }}</strong><p><x-site::lines :text="$step->text('text')" /></p></div>
      @endforeach
    </div>
    @endif
  </div>
</section>
@endif

@if ($academics->filled('curriculum.heading', 'curriculum.line') || $clusters !== [])
<section class="section section--tint">
  <div class="container">
    @if ($academics->filled('curriculum.heading', 'curriculum.line'))
    <div class="section-head">
      @if ($academics->filled('curriculum.heading'))
      <h2>{{ $academics->text('curriculum.heading') }}</h2>
      @endif
      @if ($academics->filled('curriculum.line'))
      <p>{{ $academics->text('curriculum.line') }}</p>
      @endif
    </div>
    @endif
    @if ($clusters !== [])
    <div class="cluster-grid reveal">
      @foreach ($clusters as $cluster)
      <div class="cluster{{ $cluster->flag('accent') ? ' cluster--accent' : '' }}"><h3>{{ $cluster->text('title') }}</h3><p><x-site::lines :text="$cluster->text('subjects')" /></p></div>
      @endforeach
    </div>
    @endif
  </div>
</section>
@endif

@if ($academics->filled('academies.heading', 'academies.line') || $cards !== [])
<section class="section" id="academies">
  <div class="container">
    @if ($academics->filled('academies.heading', 'academies.line'))
    <div class="section-head">
      @if ($academics->filled('academies.heading'))
      <h2>{{ $academics->text('academies.heading') }}</h2>
      @endif
      @if ($academics->filled('academies.line'))
      <p>{{ $academics->text('academies.line') }}</p>
      @endif
    </div>
    @endif
    @if ($cards !== [])
    <div class="cards reveal">
      @foreach ($cards as $card)
      <div class="card">
        <x-site::photo :photo="$urls->photo($card->photo('photo'), 960)" :label="filled($card->alt('photo')) ? $card->alt('photo') : $card->text('title')" :preview="$site->preview" />
        <div class="card-body"><h3>{{ $card->text('title') }}</h3><p><x-site::lines :text="$card->text('text')" /></p></div>
      </div>
      @endforeach
    </div>
    @endif
  </div>
</section>
@endif

@if ($academics->filled('cta.line'))
<section class="cta-band">
  <div class="container">
    <h2>{{ $academics->text('cta.line') }}</h2>
    @if ($academics->filled('cta.button'))
    <a class="btn btn--white" href="{{ $urls->target('gallery') }}">{{ $academics->text('cta.button') }}</a>
    @endif
  </div>
</section>
@endif
@endsection
