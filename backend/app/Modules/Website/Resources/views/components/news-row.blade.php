{{--
    One post in the demo's news list (`.news-row`): its kind's chip, its title (a vacancy's job type and apply-by date
    under it), and the date shown; the row links to the article. $post (WebsitePost), $urls (SiteUrls).
--}}
@props(['post', 'urls'])
@php
    $details = array_filter([$post->job_type, $post->apply_by !== null ? __('website.public.news.apply_by', ['date' => $post->apply_by->format('j M Y')]) : null]);
@endphp
<a class="news-row" href="{{ $urls->to('news.show', ['slug' => $post->slug]) }}"><span class="{{ $post->kind->chipClass() }}">{{ $post->kind->label() }}</span><span class="news-title">{{ $post->title }}@if ($details !== [])<small>{{ implode(' · ', $details) }}</small>@endif</span><time datetime="{{ $post->shown_on->toDateString() }}">{{ $post->shown_on->format('j M Y') }}</time></a>
