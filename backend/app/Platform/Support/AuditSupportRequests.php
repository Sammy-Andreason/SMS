<?php

declare(strict_types=1);

namespace App\Platform\Support;

use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use Illuminate\Http\Request;

/**
 * Writes one `support.request` audit event (via support) for every school request made as support only: a platform
 * owner under a support grant (ARCHITECTURE 2.4, 3.5). The tenant middlewares call it once the access is bound, so
 * no school route can skip it. `after` holds the method and path of the request really made; for a Livewire update
 * (the update endpoint) it adds the page the component was opened on.
 */
final readonly class AuditSupportRequests
{
    public const string ACTION = 'support.request';

    public function __construct(private AuditWriter $audit) {}

    /** $page is the request the middleware sees: on a Livewire update, Livewire's stand-in for the page. */
    public function record(Request $page): void
    {
        if (AccessContext::current()?->isSupportOnly() !== true) {
            return;
        }

        $real = request();

        $after = ['method' => $real->method(), 'path' => $real->path()];
        if ($page->path() !== $real->path()) {
            $after['page'] = $page->path();
        }

        $this->audit->record(self::ACTION, after: $after);
    }
}
