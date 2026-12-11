<?php

declare(strict_types=1);

namespace App\Modules\Website\Models;

use App\Modules\Website\Database\Factories\WebsitePageFactory;
use App\Modules\Website\PageKey;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One page's text of the school's website (website plan W9): its published content (what visitors see, read through
 * Queries\PublicSite), the draft staff are editing (shown only in the staff preview), as Pages\PageSchema's boxes.
 * Written only through SavePageDraft, PublishPage, DiscardPageDraft and EnsurePages.
 *
 * @property string $id
 * @property string $school_id
 * @property PageKey $key
 * @property array<mixed> $published
 * @property array<mixed>|null $draft
 * @property CarbonImmutable|null $published_at null until first published
 */
#[Fillable(['key', 'published', 'draft', 'published_at'])]
#[Classified(DataClass::Config)]
#[UseFactory(WebsitePageFactory::class)]
class WebsitePage extends Model
{
    /** @use HasFactory<WebsitePageFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'website_pages';

    /**
     * Locks this page's row FOR UPDATE until the transaction ends and reads it again as stored, so an Action decides
     * from the stored draft and published text, not from a copy another editor has changed since.
     */
    public function lockAsStored(): void
    {
        $this->setRawAttributes(self::query()->lockForUpdate()->findOrFail($this->id)->getAttributes(), sync: true);
    }

    public function isPublished(): bool
    {
        return $this->published_at !== null;
    }

    /** The page's state in words: not published yet, published, or published with a draft. */
    public function statusLabel(): string
    {
        return (string) __(match (true) {
            ! $this->isPublished() => 'website.pages.status.never',
            $this->draft !== null => 'website.pages.status.changed',
            default => 'website.pages.status.published',
        });
    }

    /** @return array<mixed> the text staff are editing: the draft, else the published text */
    public function editing(): array
    {
        return $this->draft ?? $this->published;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'key' => PageKey::class,
            'published' => 'array',
            'draft' => 'array',
            'published_at' => 'immutable_datetime',
        ];
    }
}
