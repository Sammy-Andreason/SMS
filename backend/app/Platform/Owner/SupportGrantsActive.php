<?php

declare(strict_types=1);

namespace App\Platform\Owner;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The schools that have granted support access right now, with when it ends (ARCHITECTURE 2.4, path 5): the only
 * caller of support_grants_active. Feeds the owner list's "Open school" link and the owner's school chooser.
 * Whether the owner is let in is still decided inside the school, per request (SchoolAccess).
 */
final class SupportGrantsActive
{
    /** @return array<string, Carbon> school id => expires at */
    public function all(): array
    {
        $grants = [];

        foreach (DB::select('select school_id, expires_at from support_grants_active()') as $row) {
            $schoolId = is_object($row) && is_string($row->school_id ?? null) ? $row->school_id : null;
            $expires = is_object($row) && is_string($row->expires_at ?? null) ? $row->expires_at : null;

            if ($schoolId !== null && $expires !== null) {
                $grants[$schoolId] = Carbon::parse($expires);
            }
        }

        return $grants;
    }
}
