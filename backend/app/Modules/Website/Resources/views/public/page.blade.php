{{--
    A page whose own view comes with W10 (About, Academics, Admissions), as the staff preview shows it until then: its
    page head only. $text (the page's text), $key (its PageKey).
--}}
@extends('website::public.layout')

@section('nav', $key->value)
@section('title', filled($text->text('seo.title')) ? $text->text('seo.title') : $key->label().' | '.$site->school->name)

@section('main')
<x-site::page-head :eyebrow="$text->text('head.eyebrow')" :title="filled($text->text('head.title')) ? $text->text('head.title') : $key->label()" :sub="$text->text('head.sub')" />
@endsection
