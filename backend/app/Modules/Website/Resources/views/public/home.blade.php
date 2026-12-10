{{-- The home page: a placeholder (the page head with the school's name) until the page text exists (W9). --}}
@extends('website::public.layout')

@section('nav', 'home')

@section('main')
<x-site::page-head :title="$site->school->name" />
@endsection
