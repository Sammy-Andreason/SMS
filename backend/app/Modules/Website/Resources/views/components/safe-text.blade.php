{{--
    Safe text (articles, page text) as the public site shows it: the stored HTML ($html) cleaned again on every render
    (SafeText::clean), with root-relative links on the site's address ($urls, SiteUrls). The only raw output in the
    Website views; a test pins that.
--}}
@props(['html', 'urls'])
{!! \App\Modules\Website\Text\SafeText::forPage($html, $urls->base()) !!}
