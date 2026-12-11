<?php

declare(strict_types=1);

namespace App\Modules\Website\Models;

use App\Modules\Website\Database\Factories\WebsitePostFactory;
use App\Modules\Website\PostKind;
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
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A News & Updates post of the school's website (W6): written by staff (Actions\SavePost), shown to visitors only
 * while published (Queries\PublicSite). Publishing and unpublishing are audited as `website.post.published` and
 * `website.post.unpublished`. Its cover, when it has one, is a photo of its own (owned by no album or event) with
 * public copies only while the post is published.
 *
 * @property string $id
 * @property string $school_id
 * @property PostKind $kind
 * @property string $title
 * @property string $slug
 * @property CarbonImmutable $shown_on
 * @property string $summary
 * @property string $body_source
 * @property string $body_html
 * @property string|null $cover_photo_id
 * @property string|null $job_type a vacancy's only
 * @property CarbonImmutable|null $apply_by a vacancy's only
 * @property PublishStatus $status
 * @property CarbonImmutable|null $published_at set exactly when published
 * @property CarbonImmutable|null $updated_at its last change (the sitemap's lastmod)
 * @property-read WebsitePhoto|null $cover
 */
#[Fillable(['kind', 'title', 'slug', 'shown_on', 'summary', 'body_source', 'body_html', 'cover_photo_id', 'job_type', 'apply_by', 'status', 'published_at'])]
#[Classified(DataClass::Config)]
#[UseFactory(WebsitePostFactory::class)]
class WebsitePost extends Model
{
    /** @use HasFactory<WebsitePostFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'website_posts';

    public function isPublished(): bool
    {
        return $this->status === PublishStatus::Published;
    }

    /**
     * Locks this post's row FOR UPDATE until the transaction ends and reads it again as stored, so an Action decides
     * from the stored status and cover, not from a copy another editor has changed since (review M1). A post deleted
     * since is not found.
     */
    public function lockAsStored(): void
    {
        $this->setRawAttributes(self::query()->lockForUpdate()->findOrFail($this->id)->getAttributes(), sync: true);
    }

    /** @return BelongsTo<WebsitePhoto, $this> */
    public function cover(): BelongsTo
    {
        return $this->belongsTo(WebsitePhoto::class, 'cover_photo_id');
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
            'kind' => PostKind::class,
            'shown_on' => 'immutable_date',
            'apply_by' => 'immutable_date',
            'status' => PublishStatus::class,
            'published_at' => 'immutable_datetime',
        ];
    }
}
