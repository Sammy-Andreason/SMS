{{--
    One News & Updates post (website plan W6), in the demo's article markup: the page head (the kind, the title, its
    chip and date, a vacancy's job type and apply-by date), the cover photo, the article through the safe text, and the
    link back to the list. Its title, description and Open Graph tags (the cover's 1600 copy, else the home page's hero's, $heroPhoto). $post (WebsitePost).
--}}
@extends('website::public.layout')

@section('nav', 'news')
@section('title', $post->title.' | '.$site->school->name)
@section('description', filled($post->summary) ? $post->summary : $post->title)
@section('og')
<x-site::og :title="$post->title" :description="filled($post->summary) ? $post->summary : $post->title" type="article" :url="$urls->absolute('news.show', ['slug' => $post->slug])" :image="$urls->photo($post->cover, 1600) ?? $urls->photo($heroPhoto ?? null, 1600)" />
@endsection

@section('main')
<section class="page-head">
  <div class="container">
    <span class="eyebrow">{{ $post->kind->label() }}</span>
    <h1>{{ $post->title }}</h1>
    <p class="page-sub"><span class="{{ $post->kind->chipClass() }}">{{ $post->kind->label() }}</span> &nbsp; <time datetime="{{ $post->shown_on->toDateString() }}">{{ $post->shown_on->format('j M Y') }}</time>@if (filled($post->job_type)) &middot; {{ $post->job_type }}@endif @if ($post->apply_by !== null) &middot; {{ __('website.public.news.apply_by', ['date' => $post->apply_by->format('j M Y')]) }}@endif</p>
  </div>
</section>

<article class="section">
  <div class="container article-body">
    <x-site::photo :photo="$urls->photo($post->cover, 960)" :label="$post->cover->alt ?? $post->title" :preview="$site->preview" />
    <x-site::safe-text :html="$post->body_html" :urls="$urls" />
    <a class="more-link" href="{{ $urls->to('news') }}">{{ __('website.public.news.back') }}</a>
  </div>
</article>
@endsection
