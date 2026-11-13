<?php

declare(strict_types=1);

namespace App\Platform\Audit;

/** The channel an audited change came through (audit_events.via; enum_check keeps the column in step). */
enum AuditVia: string
{
    case Web = 'web';
    case Api = 'api';
    case Job = 'job';
    case Console = 'console';
    /** The actor's only role in the school is Support (a platform owner under a support grant). */
    case Support = 'support';
}
