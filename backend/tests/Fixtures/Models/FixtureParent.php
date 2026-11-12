<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Tests\Fixtures\Factories\FixtureParentFactory;

/**
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property string $status
 */
#[Fillable(['name', 'status'])]
#[Classified(DataClass::Master)]
#[UseFactory(FixtureParentFactory::class)]
class FixtureParent extends Model
{
    /** @use HasFactory<FixtureParentFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'fixture_parents';
}
