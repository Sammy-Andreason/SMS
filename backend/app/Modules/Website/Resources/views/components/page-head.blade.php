{{-- The demo's `.page-head`: an eyebrow, the page's heading and a line under it, each left out when empty. --}}
@props(['eyebrow' => null, 'title', 'sub' => null])
<section class="page-head">
  <div class="container">
    @if (filled($eyebrow))<span class="eyebrow">{{ $eyebrow }}</span>@endif
    <h1>{{ $title }}</h1>
    @if (filled($sub))<p class="page-sub">{{ $sub }}</p>@endif
  </div>
</section>
