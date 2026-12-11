{{--
    The gallery (website plan W8): the demo's gallery page. $albums (the albums with a public photo, in the gallery's
    order, each with its public photos by position), $text (the page's text, W9: its head, title and description; a box
    left blank shows the fixed text).
--}}
@extends('website::public.layout')

@section('nav', 'gallery')
@section('title', filled($text->text('seo.title')) ? $text->text('seo.title') : __('website.public.gallery.title').' | '.$site->school->name)
@if (filled($text->text('seo.description')))
@section('description', $text->text('seo.description'))
@endif

@section('main')
<section class="page-head">
  <div class="container">
    <span class="eyebrow">{{ filled($text->text('head.eyebrow')) ? $text->text('head.eyebrow') : __('website.public.gallery.eyebrow') }}</span>
    <h1>{{ filled($text->text('head.title')) ? $text->text('head.title') : __('website.public.gallery.heading', ['school' => $site->school->name]) }}</h1>
    <p class="page-sub">{{ filled($text->text('head.sub')) ? $text->text('head.sub') : __('website.public.gallery.sub') }}</p>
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
