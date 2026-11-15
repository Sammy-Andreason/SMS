<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * A fixture row frozen once paid, whose status may leave only to void (freezeRows with an exit).
 *
 * @property string $id
 */
#[Classified(DataClass::Fact)]
class FixtureFrozenExit extends Model
{
    use BelongsToSchool;

    protected $table = 'fixture_frozen_exit';
}
