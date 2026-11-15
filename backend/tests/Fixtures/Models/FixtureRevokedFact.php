<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * The canary: a Fact whose grants are revoked by hand, with no insert-only trigger.
 *
 * @property string $id
 */
#[Classified(DataClass::Fact)]
class FixtureRevokedFact extends Model
{
    use BelongsToSchool;

    protected $table = 'fixture_revoked_facts';
}
