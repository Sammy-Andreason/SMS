{{--
    Every public page (website plan, Demo to views): the demo's head, header and footer, with the demo's own stylesheet
    and script under public/website-assets (never the staff UI kit's). Sections: title, description, og (Open Graph
    tags), nav (the active nav entry's key) and main. Reads $site (SiteContext), $urls (SiteUrls) and $siteText (the
    `site` page's text, W9: logo, name, footer lines, email, Facebook, the site's own title and description); the
    school's name stands in where the name is blank. The nav shows the pages the site has (SiteUrls::has).

    The script guard (Review Focus 2): the head script adds `js` (which lets scroll-reveal and the quotes carousel hide
    content until main.js shows it) and takes it away again after 3 seconds unless main.js has set
    window.__siteReady as its last line; a main.js that fails to load takes it away at once (onerror). So content is
    never left hidden when main.js is blocked, throws or never finishes.

    Search (W12, N30): a page under /site/{slug} (and the preview) carries noindex; a page on the school's own domain
    a canonical link to its own address, except the not-found page ($notFound, NotFound::page).
--}}
@php
    $explore = ['about' => 'website.public.nav.about', 'academics' => 'website.public.nav.academics', 'admissions' => 'website.public.nav.admissions', 'gallery' => 'website.public.nav.gallery'];
    $updates = ['events' => 'website.public.nav.events', 'news' => 'website.public.nav.news'];
    $nav = ['home' => 'website.public.nav.home', 'about' => 'website.public.nav.about', 'academics' => 'website.public.nav.academics', 'admissions' => 'website.public.nav.admissions', 'events' => 'website.public.nav.events', 'news' => 'website.public.nav.news', 'gallery' => 'website.public.nav.gallery', 'contact' => 'website.public.nav.contact'];
    $active = trim($__env->yieldContent('nav'));
    $logo = $urls->photo($siteText->photo('logo'), 480);
    $nameLine = $siteText->text('name.line1');
    $smallLine = $siteText->text('name.line2');
    $footerLines = array_filter([$siteText->text('footer.line'), $siteText->text('footer.address')], 'filled');
    $email = $siteText->text('email');
    $facebook = $siteText->text('facebook');
    $noindex = $site->preview || $site->mode === \App\Modules\Website\Site\SiteContext::SLUG;
    $canonical = ($notFound ?? false) ? null : $urls->canonical();
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>@hasSection('title')@yield('title')@else{{ filled($siteText->text('seo.title')) ? $siteText->text('seo.title') : $site->school->name }}@endif</title>
  @hasSection('description')<meta name="description" content="@yield('description')">@elseif (filled($siteText->text('seo.description')))<meta name="description" content="{{ $siteText->text('seo.description') }}">@endif
  @if ($noindex)
  <meta name="robots" content="noindex">
  @elseif ($canonical !== null)
  <link rel="canonical" href="{{ $canonical }}">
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
      @if ($logo !== null)
      <img src="{{ $logo }}" alt="{{ $siteText->alt('logo') }}">
      @endif
      @if (filled($nameLine))
      <span>{{ $nameLine }}@if (filled($smallLine))<br><small>{{ $smallLine }}</small>@endif</span>
      @else
      <span>{{ $site->school->name }}</span>
      @endif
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
        @if ($logo !== null)
        <img src="{{ $logo }}" alt="{{ $siteText->alt('logo') }}">
        @endif
        @if (filled($nameLine))
        <span>{{ $nameLine }}@if (filled($smallLine))<br><small>{{ $smallLine }}</small>@endif</span>
        @else
        <span>{{ $site->school->name }}</span>
        @endif
      </a>
      @if ($footerLines !== [])
      <p>@foreach ($footerLines as $line)@if (! $loop->first)<br>@endif{{ $line }}@endforeach</p>
      @endif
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
    @if (filled($email) || filled($facebook) || $urls::has('contact'))
    <div class="footer-col">
      <p class="footer-col-head">{{ __('website.public.footer.contact') }}</p>
      @if (filled($email))
      <a href="mailto:{{ $email }}">{{ $email }}</a>
      @endif
      @if (filled($facebook))
      <a href="{{ $facebook }}" target="_blank" rel="noopener">{{ __('website.public.footer.facebook') }}</a>
      @endif
      @if ($urls::has('contact'))
      <a href="{{ $urls->to('contact') }}">{{ __('website.public.footer.map') }}</a>
      @endif
    </div>
    @endif
  </div>
  <div class="container footer-bottom">
    @if (filled($siteText->text('footer.copyright')))
    <p>{{ $siteText->text('footer.copyright') }}</p>
    @else
    <p>&copy; {{ $site->school->name }}</p>
    @endif
  </div>
</footer>

<script src="{{ asset('website-assets/js/main.js') }}" onerror="document.documentElement.classList.remove('js')"></script>
</body>
</html>
