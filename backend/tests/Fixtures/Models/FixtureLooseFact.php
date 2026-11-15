<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * The canary: a Fact with neither revoked grants nor the freeze trigger.
 *
 * @property string $id
 */
#[Classified(DataClass::Fact)]
class FixtureLooseFact extends Model
{
    use BelongsToSchool;

    protected $table = 'fixture_loose_facts';
}
