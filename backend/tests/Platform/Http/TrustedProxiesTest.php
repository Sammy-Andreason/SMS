<?php

declare(strict_types=1);

use App\Platform\Http\TrustedProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Behind nginx or a CDN every request arrives from the proxy's address. The per-address sign-in caps and the
// audit log need the client's, so the proxies to trust are configured (TRUSTED_PROXIES); none by default.

beforeEach(function (): void {
    Route::get('probe/ip', fn (Request $request): array => ['ip' => $request->ip()]);
});

function ipSeenThrough(string $proxy, string $forwardedFor): mixed
{
    return http()->withServerVariables(['REMOTE_ADDR' => $proxy])->withHeaders(['X-Forwarded-For' => $forwardedFor])->getJson('probe/ip')->json('ip');
}

it('trusts no proxy by default, so a forwarded address is ignored', function (): void {
    expect(config('trustedproxy.proxies'))->toBe([]);
    expect(ipSeenThrough('10.0.0.1', '203.0.113.5'))->toBe('10.0.0.1');
});

it('takes the client address from a configured proxy only', function (): void {
    config(['trustedproxy.proxies' => ['10.0.0.1']]);
    TrustedProxies::apply();

    expect(ipSeenThrough('10.0.0.1', '203.0.113.5'))->toBe('203.0.113.5')
        // Anyone else claiming a forwarded address is not believed.
        ->and(ipSeenThrough('198.51.100.7', '203.0.113.5'))->toBe('198.51.100.7');
});

it('reads a comma-separated list, or * for every proxy, from TRUSTED_PROXIES', function (): void {
    expect(TrustedProxies::parse(null))->toBe([])
        ->and(TrustedProxies::parse(''))->toBe([])
        ->and(TrustedProxies::parse(' 10.0.0.1 , 10.0.0.0/8 '))->toBe(['10.0.0.1', '10.0.0.0/8'])
        ->and(TrustedProxies::parse('*'))->toBe('*');
});
