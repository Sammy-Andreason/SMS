{{--
    A refusal on a public site (WebsiteServiceProvider, plan N27): 404 before the school is known or with the website
    off, 419, 429, 413. Standalone, in the site's stylesheet and fonts, and reading no school content (it may render before any
    school is set, and must be the same page for every unknown or closed address): the page head with one line, and a
    link to the site's home as the request names it ($home).
--}}
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex">
  <title>{{ __($line) }}</title>
  <x-site::fonts />
  <link rel="stylesheet" href="{{ \App\Modules\Website\Site\SiteAssets::url('css/styles.css') }}">
</head>
<body>
<main>
<x-site::page-head :title="__($line)" />
<section class="section">
  <div class="container">
    <a class="btn btn--solid" href="{{ $home }}">{{ __('website.public.refused.home') }}</a>
  </div>
</section>
</main>
</body>
</html>
