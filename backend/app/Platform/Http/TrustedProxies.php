<?php

declare(strict_types=1);

namespace App\Platform\Http;

use Illuminate\Http\Middleware\TrustProxies;

/**
 * Which reverse proxies may tell us the client's address (X-Forwarded-For). None by default: a deployment
 * behind nginx or a CDN sets TRUSTED_PROXIES, or every request would carry the proxy's address, the per-address
 * sign-in caps would throttle the whole platform, and the audit log's ip would be useless.
 */
final class TrustedProxies
{
    /** Applies config('trustedproxy.proxies') to the framework's TrustProxies middleware. */
    public static function apply(): void
    {
        $proxies = config('trustedproxy.proxies');

        if ($proxies === '*') {
            TrustProxies::at('*');

            return;
        }

        TrustProxies::at(array_values(array_filter(is_array($proxies) ? $proxies : [], is_string(...))));
    }

    /**
     * @return list<string>|'*' addresses or CIDR ranges; '*' trusts whatever connects (only behind a private network)
     */
    public static function parse(?string $value): array|string
    {
        $value = trim((string) $value);

        if ($value === '*') {
            return '*';
        }

        return array_values(array_filter(array_map(trim(...), explode(',', $value)), fn (string $part): bool => $part !== ''));
    }
}
