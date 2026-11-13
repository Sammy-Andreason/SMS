<?php

declare(strict_types=1);

namespace App\Platform\Audit;

/** The one reading of a person's reason for a write (an archive's, a void's): trimmed, and blank means none. */
final class AuditReason
{
    public static function normalise(?string $reason): ?string
    {
        $reason = $reason === null ? '' : trim($reason);

        return $reason === '' ? null : $reason;
    }
}
