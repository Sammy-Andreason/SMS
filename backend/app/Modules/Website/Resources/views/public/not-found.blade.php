{{-- The site's not-found page (NotFound), answered with 404: the page head and a link to the site's home. --}}
@extends('website::public.layout')

@section('title', __('website.public.not_found.title').' | '.$site->school->name)

@section('main')
<x-site::page-head :title="__('website.public.not_found.title')" :sub="__('website.public.not_found.text')" />
<section class="section">
  <div class="container">
    <a class="btn btn--solid" href="{{ $urls->to('home') }}">{{ __('website.public.not_found.home') }}</a>
  </div>
</section>
@endsection
