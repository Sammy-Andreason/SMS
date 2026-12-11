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
 * An event of the school's website (W4 made the table so photos can belong to one; W7 its screens and Actions). A
 * photo added to a published event is published at once; one added to a draft waits for the event's publish.
 * Publishing and unpublishing are audited as `website.event.published` and `website.event.unpublished`. It is upcoming
 * on the public site until its last day (lastDay()) has passed in the school's time zone (Queries\PublicSite).
 *
 * @property string $id
 * @property string $school_id
 * @property string $title
 * @property string $slug
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on null: one day
 * @property string|null $starts_at null: all day; as Postgres gives it back, `HH:MM:SS`
 * @property string|null $place
 * @property EventType $type
 * @property string|null $note
 * @property string|null $write_up_source
 * @property string|null $write_up_html
 * @property PublishStatus $status
 * @property CarbonImmutable|null $published_at set exactly when published
 * @property CarbonImmutable|null $updated_at its last change (the sitemap's lastmod)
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

    /** Its last day: the end, or the start for a one-day event. */
    public function lastDay(): CarbonImmutable
    {
        return $this->ends_on ?? $this->starts_on;
    }

    /** Whether it runs over more than one day. */
    public function spansDays(): bool
    {
        return $this->ends_on !== null && $this->ends_on->greaterThan($this->starts_on);
    }

    /**
     * Its days as the site shows them: `20 Nov`, `20–22 Nov`, `28 Nov–2 Dec`, `30 Dec 2026–2 Jan 2027` (an en dash in
     * a range, plan N10); with the year at the end when $withYear (`20–22 Nov 2026`), always across two years.
     */
    public function days(bool $withYear = false): string
    {
        $start = $this->starts_on;
        $end = $this->lastDay();
        $year = $withYear ? ' '.$end->format('Y') : '';

        return match (true) {
            ! $this->spansDays() => $start->format('j M').$year,
            $start->format('Y-m') === $end->format('Y-m') => $start->format('j').'–'.$end->format('j M').$year,
            $start->year === $end->year => $start->format('j M').'–'.$end->format('j M').$year,
            default => $start->format('j M Y').'–'.$end->format('j M Y'),
        };
    }

    /** Its time as the site shows it (`9:00 am`), or null for an all-day event. */
    public function time(): ?string
    {
        return $this->starts_at === null ? null : CarbonImmutable::createFromFormat('H:i', substr($this->starts_at, 0, 5))?->format('g:i a');
    }

    /** @return HasMany<WebsitePhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(WebsitePhoto::class, 'event_id');
    }

    /** @return array<string, string> */
    protected function auditStatusVerbs(): array
    {
        return [PublishStatus::Published->value => 'published', PublishStatus::Draft->value => 'unpublished'];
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
