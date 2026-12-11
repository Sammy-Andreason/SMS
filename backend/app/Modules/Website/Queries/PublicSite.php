<?php

declare(strict_types=1);

namespace App\Modules\Website\Queries;

use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\PostKind;
use App\Modules\Website\PublishStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The only class the public website's controllers read through (website plan, Global Constraints, "Public reads"; an
 * architecture rule pins it): every method returns published rows of the current school only, under RLS. Drafts are
 * read only by the staff preview routes, under website.manage. The layout reads only the current school's name until
 * the site's own page text exists (W9).
 */
final readonly class PublicSite
{
    /** News & Updates posts a page (plan N19). */
    public const int POSTS_PER_PAGE = 10;

    /**
     * Page $page of the published posts, of $kind or of every kind: the date shown, newest first, then the one
     * published last first; each with its cover.
     *
     * @return LengthAwarePaginator<int, WebsitePost>
     */
    public function posts(?PostKind $kind, int $page): LengthAwarePaginator
    {
        return $this->publishedPosts()
            ->when($kind !== null, fn (Builder $query) => $query->where('kind', $kind))
            ->paginate(self::POSTS_PER_PAGE, page: max(1, $page));
    }

    /** The published post whose slug is $slug, with its cover; null for a draft or none. */
    public function post(string $slug): ?WebsitePost
    {
        return $this->publishedPosts()->where('slug', $slug)->first();
    }

    /**
     * The $count latest published posts (the home page's column, W9).
     *
     * @return Collection<int, WebsitePost>
     */
    public function latestPosts(int $count): Collection
    {
        return $this->publishedPosts()->limit($count)->get();
    }

    /** @return Builder<WebsitePost> */
    private function publishedPosts(): Builder
    {
        return WebsitePost::query()
            ->where('status', PublishStatus::Published)
            ->with('cover')
            ->orderByDesc('shown_on')
            ->orderByDesc('published_at')
            ->orderByDesc('id');
    }
}
