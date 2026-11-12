<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Tests\Fixtures\Factories\FixtureNoRlsFactory;

/**
 * Canary: scoped in Eloquent, but its table (fixture_bad_no_rls) has no row level security,
 * so raw SQL sees every school's rows.
 *
 * @property string $id
 * @property string $school_id
 */
#[Classified(DataClass::Config)]
#[UseFactory(FixtureNoRlsFactory::class)]
class FixtureNoRls extends Model
{
    /** @use HasFactory<FixtureNoRlsFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'fixture_bad_no_rls';
}
