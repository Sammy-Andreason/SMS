{{--
    One person of Our People in the demo's `.person` markup: the round photo, the name and the role. With no photo on
    the site, a blank circle of the photo's size (decorative, hidden from screen readers) keeps the name level with its
    neighbours' (WR105); the staff preview shows the striped placeholder instead. $person (WebsitePerson, named),
    $urls (SiteUrls), $preview.
--}}
@props(['person', 'urls', 'preview' => false])
@php $photo = $urls->photo($person->photo, 480); @endphp
<div class="person">
  @if (filled($photo) || $preview)
  <x-site::photo :photo="$photo" :label="(string) $person->name" round :preview="$preview" />
  @else
  <div class="photo photo--round photo--blank" aria-hidden="true"></div>
  @endif
  <strong>{{ $person->name }}</strong><br><small>{{ $person->role }}</small>
</div>
