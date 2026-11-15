<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * An insert-only fixture row (insertOnly).
 *
 * @property string $id
 */
#[Classified(DataClass::Fact)]
class FixtureInsertOnly extends Model
{
    use BelongsToSchool;

    protected $table = 'fixture_insert_only';
}
