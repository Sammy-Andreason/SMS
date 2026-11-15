<?php

declare(strict_types=1);

namespace App\Platform\Owner;

use Illuminate\Support\Facades\DB;

/**
 * Per-school usage for the owner panel (ARCHITECTURE 2.4, path 3): the only caller of owner_usage_counts. Counts
 * only; the owner panel can read nothing else about a school.
 */
final class OwnerUsage
{
    /** @return array<string, array{students: int, staff: int, active_users: int, sms_sent: int}> school id => counts */
    public function all(): array
    {
        $usage = [];

        foreach (DB::select('select school_id, students, staff, active_users, sms_sent from owner_usage_counts()') as $row) {
            if (! is_object($row) || ! is_string($row->school_id ?? null)) {
                continue;
            }

            $usage[$row->school_id] = [
                'students' => self::count($row, 'students'),
                'staff' => self::count($row, 'staff'),
                'active_users' => self::count($row, 'active_users'),
                'sms_sent' => self::count($row, 'sms_sent'),
            ];
        }

        return $usage;
    }

    private static function count(object $row, string $column): int
    {
        $value = $row->{$column} ?? 0;

        return is_numeric($value) ? (int) $value : 0;
    }
}
