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
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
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

    /**
     * @return HasMany<FixtureChild, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(FixtureChild::class, 'parent_id');
    }

    /**
     * Never queried: a relation shape for the Livewire write canaries.
     *
     * @return BelongsToMany<FixtureParent, $this>
     */
    public function siblings(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'fixture_parent_siblings', 'parent_id', 'sibling_id');
    }
}
