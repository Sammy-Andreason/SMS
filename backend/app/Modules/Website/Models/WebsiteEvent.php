<?php

declare(strict_types=1);

namespace App\Modules\Website\Models;

use App\Modules\Website\Database\Factories\WebsiteEventFactory;
use App\Modules\Website\EventType;
use App\Modules\Website\PublishStatus;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An event of the school's website (W7 adds its screens and Actions; made here so photos can belong to one). A
 * photo added to a published event is published at once; one added to a draft waits for the event's publish.
 *
 * @property string $id
 * @property string $school_id
 * @property string $title
 * @property string $slug
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on null: one day
 * @property string|null $starts_at null: all day
 * @property string|null $place
 * @property EventType $type
 * @property string|null $note
 * @property string|null $write_up_source
 * @property string|null $write_up_html
 * @property PublishStatus $status
 * @property CarbonImmutable|null $published_at set exactly when published
 */
#[Fillable(['title', 'slug', 'starts_on', 'ends_on', 'starts_at', 'place', 'type', 'note', 'write_up_source', 'write_up_html', 'status', 'published_at'])]
#[Classified(DataClass::Config)]
#[UseFactory(WebsiteEventFactory::class)]
class WebsiteEvent extends Model
{
    /** @use HasFactory<WebsiteEventFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'website_events';

    public function isPublished(): bool
    {
        return $this->status === PublishStatus::Published;
    }

    /** @return HasMany<WebsitePhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(WebsitePhoto::class, 'event_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'type' => EventType::class,
            'status' => PublishStatus::class,
            'published_at' => 'immutable_datetime',
        ];
    }
}
