{{--
    One person of Our People in the demo's `.person` markup: the round photo (left out when none on the site, striped in
    the preview), the name and the role. $person (WebsitePerson, named), $urls (SiteUrls), $preview.
--}}
@props(['person', 'urls', 'preview' => false])
<div class="person">
  <x-site::photo :photo="$urls->photo($person->photo, 480)" :label="(string) $person->name" round :preview="$preview" />
  <strong>{{ $person->name }}</strong><br><small>{{ $person->role }}</small>
</div>
