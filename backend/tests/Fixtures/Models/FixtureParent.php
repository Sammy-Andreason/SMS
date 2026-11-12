<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property string $status
 */
#[Fillable(['name', 'status'])]
class FixtureParent extends Model
{
    use BelongsToSchool;

    protected $table = 'fixture_parents';
}
