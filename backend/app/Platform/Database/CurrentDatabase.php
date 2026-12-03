<?php

declare(strict_types=1);

namespace App\Platform\Database;

use Illuminate\Support\Facades\DB;

/** The name of the database the app's own connection is on, as the server reports it (the dry run's check, C16). */
final class CurrentDatabase
{
    public static function name(): string
    {
        $row = DB::selectOne('select current_database() as name');

        return is_object($row) && is_string($row->name ?? null) ? $row->name : '';
    }
}
