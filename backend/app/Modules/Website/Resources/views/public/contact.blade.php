{{--
    Contact (website plan W9, Demo to views): the page head, the map (its embed address built from the place name
    only, PageContent::mapEmbed), the contact details (the `site` page's email, phone and Facebook link, this page's
    address) and the quick message form. $contact (the page's text: published, or the draft in the preview),
    $siteText. The demo's em dash after each label is a colon (N10).
--}}
@extends('website::public.layout')

@php
    $map = $contact->mapEmbed('place');
    $email = $siteText->text('email');
    $phone = $siteText->text('phone');
    $facebook = $siteText->text('facebook');
    $address = $contact->text('address');
@endphp

@section('nav', 'contact')
@section('title', filled($contact->text('seo.title')) ? $contact->text('seo.title') : __('website.public.contact.title').' | '.$site->school->name)
@if (filled($contact->text('seo.description')))
@section('description', $contact->text('seo.description'))
@endif

@section('main')
<x-site::page-head :eyebrow="$contact->text('head.eyebrow')" :title="filled($contact->text('head.title')) ? $contact->text('head.title') : __('website.public.contact.title')" :sub="$contact->text('head.sub')" />

<section class="section">
  <div class="container contact-grid">
    @if ($map !== null)
    <div class="map-frame">
      <iframe
        title="{{ __('website.public.contact.map', ['place' => $contact->text('place')]) }}"
        src="{{ $map }}"
        loading="lazy" referrerpolicy="no-referrer-when-downgrade" allowfullscreen></iframe>
    </div>
    @endif
    <div>
      @if ($contact->filled('heading'))
      <h2>{{ $contact->text('heading') }}</h2>
      @endif
      @if (filled($email) || filled($phone) || filled($address) || filled($facebook))
      <ul class="points contact-list">
        @if (filled($email))
        <li><b>{{ __('website.public.contact.email') }}</b>: <a href="mailto:{{ $email }}">{{ $email }}</a></li>
        @endif
        @if (filled($phone))
        <li><b>{{ __('website.public.contact.phone') }}</b>: <a href="tel:{{ $phone }}">{{ $phone }}</a></li>
        @endif
        @if (filled($address))
        <li><b>{{ __('website.public.contact.address') }}</b>: {{ $address }}</li>
        @endif
        @if (filled($facebook))
        <li><b>{{ __('website.public.contact.facebook') }}</b>: <a href="{{ $facebook }}" target="_blank" rel="noopener">{{ $site->school->name }}</a></li>
        @endif
      </ul>
      @endif
      <x-site::contact-form :heading="$contact->text('message.heading')" :action="$urls->to('forms.contact')" />
    </div>
  </div>
</section>
@endsection
