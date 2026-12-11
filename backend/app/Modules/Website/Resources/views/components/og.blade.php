{{--
    Open Graph and Twitter card tags for a page's link preview (website plan W6): its title and description, its type
    (`article` for a post), its absolute address, and its photo's absolute address when it has one ($image null: no
    og:image; the home hero's becomes the fallback once the page text exists, W9).
--}}
@props(['title', 'description', 'type' => 'website', 'url', 'image' => null])
<meta property="og:title" content="{{ $title }}">
<meta property="og:description" content="{{ $description }}">
<meta property="og:type" content="{{ $type }}">
<meta property="og:url" content="{{ $url }}">
@if (filled($image))
<meta property="og:image" content="{{ $image }}">
@endif
<meta name="twitter:card" content="summary_large_image">
