<?php

declare(strict_types=1);

use App\Platform\Http\TrustedProxies;

return [
    // Comma-separated addresses or CIDR ranges of the reverse proxies in front of the app, or * for all.
    // Empty (the default) trusts none, so X-Forwarded-For is ignored. Set it in Stage 1A for the real server:
    // the sign-in caps per address and the audit log's ip both read the client address.
    'proxies' => TrustedProxies::parse(env('TRUSTED_PROXIES')),
];
