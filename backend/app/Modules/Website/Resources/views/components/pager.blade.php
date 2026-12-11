{{--
    The news list's pager (plan N8): two `.more-link` links, "Newer" to the page before and "Older" to the page after,
    each shown only when there is such a page; $query (the list's other parameters, the kind) is kept. $posts (the
    page, a LengthAwarePaginator), $urls (SiteUrls), $route (the list's route name).
--}}
@props(['posts', 'urls', 'route', 'query' => []])
@if ($posts->hasPages())
<div class="pager">
  @if ($posts->currentPage() > 1)
    <a class="more-link" href="{{ $urls->to($route, $posts->currentPage() > 2 ? [...$query, 'page' => $posts->currentPage() - 1] : $query) }}">{{ __('website.public.news.newer') }}</a>
  @else
    <span></span>
  @endif
  @if ($posts->hasMorePages())
    <a class="more-link" href="{{ $urls->to($route, [...$query, 'page' => $posts->currentPage() + 1]) }}">{{ __('website.public.news.older') }}</a>
  @endif
</div>
@endif
