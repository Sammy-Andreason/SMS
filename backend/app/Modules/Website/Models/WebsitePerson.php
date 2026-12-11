<?php

declare(strict_types=1);

namespace App\Modules\Website\Models;

use App\Modules\Website\Database\Factories\WebsitePersonFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person of Our People on the About page (website plan W10): their group, name, role and photo. A person with no
 * name is kept for staff to fill in and hidden from the public, photo included: their photo has public copies only
 * while they have a name (Actions\SavePerson). The photo is one of their own, owned by no album or event.
 *
 * @property string $id
 * @property string $school_id
 * @property string $group_id
 * @property string|null $name null: hidden from the public
 * @property string $role
 * @property string|null $photo_id
 * @property int $position
 * @property-read WebsitePhoto|null $photo
 * @property-read WebsitePeopleGroup $group
 */
#[Fillable(['group_id', 'name', 'role', 'photo_id', 'position'])]
#[Classified(DataClass::Config)]
#[UseFactory(WebsitePersonFactory::class)]
class WebsitePerson extends Model
{
    /** @use HasFactory<WebsitePersonFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'website_people';

    /** @return BelongsTo<WebsitePeopleGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(WebsitePeopleGroup::class, 'group_id');
    }

    /** @return BelongsTo<WebsitePhoto, $this> */
    public function photo(): BelongsTo
    {
        return $this->belongsTo(WebsitePhoto::class, 'photo_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['position' => 'integer'];
    }
}
