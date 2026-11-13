<?php

declare(strict_types=1);

namespace App\Platform\Identity;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which school records take part in login: staff not archived, any guardian, and a student with login_enabled
 * and status active. The one PHP copy of the rule; the identity definer functions hold the SQL copy, and
 * ContactDirectoryTest keeps the two equal.
 */
final class LoginRecords
{
    /** The login-eligible records of one kind in the current school (read under RLS). */
    public static function eligible(SubjectKind $kind): Builder
    {
        $query = DB::table($kind->table());

        return match ($kind) {
            SubjectKind::Staff => $query->whereNull('archived_at'),
            SubjectKind::Guardian => $query,
            SubjectKind::Student => $query->where('login_enabled', true)->where('status', 'active'),
        };
    }
}
