<?php

declare(strict_types=1);

namespace App\Modules\Website\Models;

use App\Modules\Website\Database\Factories\WebsitePeopleGroupFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A group of Our People on the About page (website plan W10): the board, the management team, the facilitators. It
 * shows on the site, in its order, while it has a person with a name (Queries\PublicSite::peopleGroups).
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property int $position
 */
#[Fillable(['name', 'position'])]
#[Classified(DataClass::Config)]
#[UseFactory(WebsitePeopleGroupFactory::class)]
class WebsitePeopleGroup extends Model
{
    /** @use HasFactory<WebsitePeopleGroupFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'website_people_groups';

    /** @return HasMany<WebsitePerson, $this> */
    public function people(): HasMany
    {
        return $this->hasMany(WebsitePerson::class, 'group_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['position' => 'integer'];
    }
}
