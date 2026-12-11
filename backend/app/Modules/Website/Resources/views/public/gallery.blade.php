{{--
    The gallery (website plan W8): the demo's gallery page. $albums (the albums with a public photo, in the gallery's
    order, each with its public photos by position). The page head is fixed text until the page text exists (W9).
--}}
@extends('website::public.layout')

@section('nav', 'gallery')
@section('title', __('website.public.gallery.title').' | '.$site->school->name)

@section('main')
<section class="page-head">
  <div class="container">
    <span class="eyebrow">{{ __('website.public.gallery.eyebrow') }}</span>
    <h1>{{ __('website.public.gallery.heading', ['school' => $site->school->name]) }}</h1>
    <p class="page-sub">{{ __('website.public.gallery.sub') }}</p>
  </div>
</section>

<section class="section">
  <div class="container">
    @foreach ($albums as $album)
    <x-site::album :album="$album" :urls="$urls" />
    @endforeach
    @if ($albums->isEmpty())
    <p>{{ __('website.public.gallery.none') }}</p>
    @endif
  </div>
</section>

<x-site::lightbox :alt="__('website.public.gallery.photo_alt')" />
@endsection
