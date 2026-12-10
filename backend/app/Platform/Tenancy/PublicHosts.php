<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Tenancy\Models\School;
use Illuminate\Http\Request;

/**
 * Staff hosts and school domains (website plan N3). A staff host (config `sites.staff_hosts`, or any IPv4 or
 * bracketed IPv6 literal) serves the staff side and `/site/{slug}`; every other host is a school's own domain and
 * serves only that school's public website, its school found by schools.website_domain.
 *
 * pattern() is the one definition: the route `where` for the host group's `{websiteHost}` and isStaffHost() both read
 * it, so a host the routes give the site is never one the rest of the code takes for a staff host, or the reverse.
 * It is negative (any host but a staff one), so an odd host (a trailing dot, an underscore) is a site's, never the
 * staff side's.
 */
final class PublicHosts
{
    /** The `www.` a visitor may type before a school's domain; the stored domain never has it. */
    private const string WWW = 'www.';

    /** Where a host ends: the string's end (the host alone), or `./` (the compiled matcher's `{host}.{path}`). */
    private const string HOST_END = '(?:$|\./)';

    /** @return list<string> the staff hosts, lowercase */
    public static function staffHosts(): array
    {
        $hosts = config('sites.staff_hosts');

        return is_array($hosts) ? array_values(array_filter($hosts, is_string(...))) : [];
    }

    /**
     * The route requirement for `{websiteHost}`: any host but a listed staff host, an IPv4 literal (four dotted
     * numbers) or a bracketed IPv6 one. Without anchors (the router adds them) and case-insensitive there, as here.
     *
     * It must hold in both forms the router matches it in. Uncached, the host alone is matched, so a host ends at
     * the string's end. Cached (`route:cache`, `optimize`), Symfony's CompiledUrlMatcher matches the host and the path
     * as one string, `{host}.{path}`, so a host ends at a `.` followed by the path's `/`. Each exclusion therefore ends
     * at either (HOST_END), and the host itself never reaches past a `/` (a host has none), so it never spills into
     * the path. CompiledPublicRoutesTest pins both forms.
     */
    public static function pattern(): string
    {
        $listed = implode('|', array_map(fn (string $host): string => preg_quote($host, '{'), self::staffHosts()));

        return '(?!(?:'.$listed.')'.self::HOST_END.')(?![0-9]{1,3}(?:\.[0-9]{1,3}){3}'.self::HOST_END.')(?!\[)[^/]+';
    }

    public static function isStaffHost(string $host): bool
    {
        return preg_match('{^(?:'.self::pattern().')$}i', $host) !== 1;
    }

    /**
     * Whether $request is for a public website: on a school's domain, or under `site/` on a staff host. Needs no
     * matched route, so a refusal raised before routing (or by a middleware) can be rendered as the site's.
     */
    public static function isSiteRequest(Request $request): bool
    {
        return ! self::isStaffHost($request->getHost()) || $request->is('site/*');
    }

    /**
     * The active school whose website_domain is $host, lowercased and with a leading `www.` dropped; null for none.
     * One query on the unique index, nothing remembered between requests (a domain changed by the owner applies at
     * once).
     */
    public static function schoolFor(string $host): ?School
    {
        $domain = strtolower($host);
        if (str_starts_with($domain, self::WWW)) {
            $domain = substr($domain, strlen(self::WWW));
        }

        return $domain === '' ? null : School::query()->active()->where('website_domain', $domain)->first();
    }
}
