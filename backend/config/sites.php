<?php

declare(strict_types=1);

// The schools' public websites (website plan, N3). Read by Platform\Tenancy\PublicHosts.

$appHost = parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST);

return [
    // The hosts that serve the staff side: `/`, `/login` and `/s/...`, and `/site/{slug}` for a school's site. Any
    // other host is a school's own domain (schools.website_domain), which serves only that school's site. STAFF_HOSTS
    // is a comma-separated list, merged with APP_URL's host, localhost and 127.0.0.1; any IP-literal host is a staff
    // host as well (a phone on the LAN). List every staff address here before a school's domain is pointed at the
    // server: a staff address missing from it would answer as a site's 404. An entry typed as an address keeps only
    // its host: a scheme (`https://`, or a bare `//`), a path, a query, a fragment, a user (`me@`) and a port
    // (`:8443`) are dropped, since a request's host has none.
    'staff_hosts' => array_values(array_unique(array_filter(array_map(
        fn (string $host): string => strtolower((string) preg_replace(['~^(?:[a-z][a-z0-9+.-]*:)?//~i', '~[/?#].*$~', '~^[^@]*@~', '~:\d+$~'], '', trim($host))),
        [...explode(',', (string) env('STAFF_HOSTS', '')), is_string($appHost) ? $appHost : '', 'localhost', '127.0.0.1'],
    ), fn (string $host): bool => $host !== ''))),

    // The slug of the one school the starting content belongs to (website plan W12, phase W2 fix wave, WR100): only it
    // is offered or loaded the starting content (its name, contact email and people). Any other school's website
    // switches on empty, for its staff to fill in. Unset (the default), no school is offered it. Typed in any letter
    // case: a slug is always lower case.
    'starting_content_school' => (static function (): ?string {
        $slug = strtolower(trim((string) env('WEBSITE_STARTING_CONTENT_SCHOOL', '')));

        return $slug === '' ? null : $slug;
    })(),

    // Where the website's starting content reads its photos (website plan W12, N28): the frozen demo's assets folder
    // at the repository's root, beside backend/. A deploy that ships only backend/ sets WEBSITE_STARTING_PHOTOS to a
    // folder holding them (a relative path is from backend/); without them the starting content loads with no photos.
    'starting_photos' => (static function (): string {
        $path = (string) env('WEBSITE_STARTING_PHOTOS', '');

        return match (true) {
            $path === '' => base_path('../website-demo/assets'),
            str_starts_with($path, '/') => $path,
            default => base_path($path),
        };
    })(),
];
