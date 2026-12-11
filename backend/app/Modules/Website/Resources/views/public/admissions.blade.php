{{--
    Admissions (website plan W10, Demo to views), in the demo's sections and classes: the page head, the four steps,
    what to bring (`documents.items`) beside the FAQ (`faq.items`, WR56) as native `details` (they open without
    JavaScript; each answer is safe text), and the `#inquiry` section the Enrol buttons link to, always there, with
    the enquiry form (W11, components/enquiry-form). $admissions (the page's text: published, or the
    draft in the staff preview). A section with nothing in it is left out.
--}}
@extends('website::public.layout')

@php
    $steps = $admissions->items('steps');
    $documents = $admissions->items('documents.items');
    $questions = $admissions->items('faq.items');
    $hasDocuments = $admissions->filled('documents.heading') || $documents !== [];
    $hasFaq = $questions !== [];
@endphp

@section('nav', 'admissions')
@section('title', filled($admissions->text('seo.title')) ? $admissions->text('seo.title') : __('website.pages.name.admissions').' | '.$site->school->name)
@if (filled($admissions->text('seo.description')))
@section('description', $admissions->text('seo.description'))
@endif

@section('main')
<x-site::page-head :eyebrow="$admissions->text('head.eyebrow')" :title="filled($admissions->text('head.title')) ? $admissions->text('head.title') : __('website.pages.name.admissions')" :sub="$admissions->text('head.sub')" />

@if ($steps !== [])
<section class="section">
  <div class="container">
    <div class="steps reveal">
      @foreach ($steps as $step)
      <div class="step"><span class="step-num">{{ $loop->iteration }}</span><strong>{{ $step->text('title') }}</strong><p><x-site::lines :text="$step->text('text')" /></p></div>
      @endforeach
    </div>
  </div>
</section>
@endif

@if ($hasDocuments || $hasFaq)
<section class="section section--tint">
  <div class="container split">
    @if ($hasDocuments)
    <div>
      @if ($admissions->filled('documents.heading'))
      <h2>{{ $admissions->text('documents.heading') }}</h2>
      @endif
      @if ($documents !== [])
      <ul class="points">
        @foreach ($documents as $document)
        <li>@if ($document->filled('label'))<b>{{ $document->text('label') }}</b>{{ $document->filled('text') ? ' ' : '' }}@endif{{ $document->text('text') }}</li>
        @endforeach
      </ul>
      @endif
    </div>
    @endif
    @if ($hasFaq)
    <div>
      @if ($admissions->filled('faq.heading'))
      <h2>{{ $admissions->text('faq.heading') }}</h2>
      @endif
      <div class="faq">
        @foreach ($questions as $question)
        <details>
          <summary>{{ $question->text('question') }}</summary>
          <x-site::safe-text :html="$question->html('answer')" :urls="$urls" />
        </details>
        @endforeach
      </div>
    </div>
    @endif
  </div>
</section>
@endif

<section class="section" id="inquiry">
  <div class="container form-wrap">
    @if ($admissions->filled('enquiry.heading', 'enquiry.line'))
    <div class="section-head">
      @if ($admissions->filled('enquiry.heading'))
      <h2>{{ $admissions->text('enquiry.heading') }}</h2>
      @endif
      @if ($admissions->filled('enquiry.line'))
      <p>{{ $admissions->text('enquiry.line') }}</p>
      @endif
    </div>
    @endif
    <x-site::enquiry-form :action="$urls->to('forms.enquiry')" />
  </div>
</section>
@endsection
