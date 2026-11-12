<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $school_id
 * @property string|null $parent_id
 * @property string $name
 */
#[Fillable(['parent_id', 'name'])]
class FixtureChild extends Model
{
    use BelongsToSchool;

    protected $table = 'fixture_children';

    /**
     * @return BelongsTo<FixtureParent, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(FixtureParent::class, 'parent_id');
    }
}
