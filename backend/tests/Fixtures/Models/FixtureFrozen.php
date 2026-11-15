<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * A frozen fixture row (freezeRows with settable-once and changeable columns).
 *
 * @property string $id
 */
#[Classified(DataClass::Fact)]
class FixtureFrozen extends Model
{
    use BelongsToSchool;

    protected $table = 'fixture_frozen';
}
