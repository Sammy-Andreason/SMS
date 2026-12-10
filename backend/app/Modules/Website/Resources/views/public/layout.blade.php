{{--
    Every public page (website plan, Demo to views): the demo's head, header and footer, with the demo's own stylesheet
    and script under public/website-assets (never the staff UI kit's). Sections: title, description, og (Open Graph
    tags), nav (the active nav entry's key) and main. Reads only $site (SiteContext) and $urls (SiteUrls); the school's
    name stands in for the logo and footer text until the site's own page text exists (W9). The nav shows the pages
    the site has (SiteUrls::has).

    The script guard (Review Focus 2): the head script adds `js` (which lets scroll-reveal and the quotes carousel hide
    content until main.js shows it) and takes it away again after 3 seconds unless main.js has set
    window.__siteReady as its last line; a main.js that fails to load takes it away at once (onerror). So content is
    never left hidden when main.js is blocked, throws or never finishes.
--}}
@php
    $explore = ['about' => 'website.public.nav.about', 'academics' => 'website.public.nav.academics', 'admissions' => 'website.public.nav.admissions', 'gallery' => 'website.public.nav.gallery'];
    $updates = ['events' => 'website.public.nav.events', 'news' => 'website.public.nav.news'];
    $nav = ['home' => 'website.public.nav.home', 'about' => 'website.public.nav.about', 'academics' => 'website.public.nav.academics', 'admissions' => 'website.public.nav.admissions', 'events' => 'website.public.nav.events', 'news' => 'website.public.nav.news', 'gallery' => 'website.public.nav.gallery', 'contact' => 'website.public.nav.contact'];
    $active = trim($__env->yieldContent('nav'));
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>@hasSection('title')@yield('title')@else{{ $site->school->name }}@endif</title>
  @hasSection('description')<meta name="description" content="@yield('description')">@endif
  @if ($site->preview)
  <meta name="robots" content="noindex">
  @endif
  @yield('og')
  <script>document.documentElement.classList.add('js'); setTimeout(function () { if (!window.__siteReady) { document.documentElement.classList.remove('js'); } }, 3000);</script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@700;800&family=Inter:wght@400;600&display=swap" rel="stylesheet" media="print" onload="this.media='all'"><noscript><link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@700;800&family=Inter:wght@400;600&display=swap" rel="stylesheet"></noscript>
  <link rel="stylesheet" href="{{ asset('website-assets/css/styles.css') }}">
</head>
<body>

@if ($site->preview)
<div role="status" style="position: sticky; top: 0; z-index: 100; background: #FFF4D6; color: #5C4300; text-align: center; font: 600 14px/1.4 system-ui, sans-serif; padding: 8px 16px; border-bottom: 1px solid #F0D88A;">{{ __('website.preview.ribbon') }}</div>
@endif

<header class="site-header">
  <div class="container header-inner">
    <a class="brand" href="{{ $urls->to('home') }}">
      <span>{{ $site->school->name }}</span>
    </a>
    <button class="nav-toggle" aria-expanded="false" aria-controls="site-nav" aria-label="{{ __('website.public.nav.menu') }}">
      <span></span><span></span><span></span>
    </button>
    <nav class="nav" id="site-nav">
      @foreach ($nav as $page => $label)
        @if ($urls::has($page))
          <a href="{{ $urls->to($page) }}" @class(['active' => $active === $page]) @if ($active === $page) aria-current="page" @endif>{{ __($label) }}</a>
        @endif
      @endforeach
      @if ($urls::has('admissions'))
        <a href="{{ $urls->to('admissions') }}#inquiry" class="btn btn--solid nav-cta">{{ __('website.public.nav.enrol') }}</a>
      @endif
    </nav>
  </div>
</header>

<main>
@yield('main')
</main>

<footer class="site-footer">
  <div class="container footer-grid">
    <div class="footer-col footer-col--brand">
      <a class="brand" href="{{ $urls->to('home') }}">
        <span>{{ $site->school->name }}</span>
      </a>
    </div>
    @foreach (['website.public.footer.explore' => $explore, 'website.public.footer.updates' => $updates] as $head => $links)
      @php $shown = array_filter($links, fn (string $label, string $page): bool => $urls::has($page), ARRAY_FILTER_USE_BOTH); @endphp
      @if ($shown !== [])
        <div class="footer-col">
          <p class="footer-col-head">{{ __($head) }}</p>
          @foreach ($shown as $page => $label)
            <a href="{{ $urls->to($page) }}">{{ __($label) }}</a>
          @endforeach
        </div>
      @endif
    @endforeach
  </div>
  <div class="container footer-bottom">
    <p>&copy; {{ $site->school->name }}</p>
  </div>
</footer>

<script src="{{ asset('website-assets/js/main.js') }}" onerror="document.documentElement.classList.remove('js')"></script>
</body>
</html>
