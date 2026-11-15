<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * A fixture row frozen once published (a conditional freezeRows).
 *
 * @property string $id
 */
#[Classified(DataClass::Fact)]
class FixtureFrozenWhen extends Model
{
    use BelongsToSchool;

    protected $table = 'fixture_frozen_when';
}
