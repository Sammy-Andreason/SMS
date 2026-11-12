<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Canary: a model on a tenant table (not in GlobalTables) that forgot BelongsToSchool.
 * The table does not exist; nothing queries it.
 */
class UnscopedModel extends Model
{
    protected $table = 'fixture_unscoped_things';
}
