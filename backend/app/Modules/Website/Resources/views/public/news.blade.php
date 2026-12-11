{{--
    News & Updates (website plan W6, N19): the demo's filter tabs as links (`?kind=`; the current one `.tab.current`
    with aria-current), the page's posts as `.news-row` rows, and the pager. $posts (a page of published posts), $kind
    (the tab's PostKind, null for all), $text (the page's text, W9: its head, title and description; a box left
    blank shows the fixed text).
--}}
@extends('website::public.layout')

@section('nav', 'news')
@section('title', filled($text->text('seo.title')) ? $text->text('seo.title') : __('website.public.news.title').' | '.$site->school->name)
@if (filled($text->text('seo.description')))
@section('description', $text->text('seo.description'))
@endif

@section('main')
<x-site::page-head :eyebrow="$text->text('head.eyebrow')" :title="filled($text->text('head.title')) ? $text->text('head.title') : __('website.public.news.title')" :sub="$text->text('head.sub')" />

<section class="section">
  <div class="container news-page">
    <div class="filter-tabs">
      @foreach (['all' => __('website.public.news.tabs.all'), 'news' => __('website.public.news.tabs.news'), 'notice' => __('website.public.news.tabs.notice'), 'circular' => __('website.public.news.tabs.circular'), 'vacancy' => __('website.public.news.tabs.vacancy')] as $value => $label)
        @php
            $tab = \App\Modules\Website\PostKind::tryFrom($value);
            $href = $urls->to('news', $tab === null ? [] : ['kind' => $tab->value]);
        @endphp
        @if ($tab === $kind)
        <a class="tab current" aria-current="page" href="{{ $href }}">{{ $label }}</a>
        @else
        <a class="tab" href="{{ $href }}">{{ $label }}</a>
        @endif
      @endforeach
    </div>
    <div class="news-list" id="news-list">
      @forelse ($posts as $post)
        <x-site::news-row :post="$post" :urls="$urls" />
      @empty
        <p>{{ __('website.public.news.none') }}</p>
      @endforelse
    </div>
    <x-site::pager :posts="$posts" :urls="$urls" route="news" :query="$kind === null ? [] : ['kind' => $kind->value]" />
  </div>
</section>
@endsection
