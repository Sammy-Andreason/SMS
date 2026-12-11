<?php

declare(strict_types=1);

namespace App\Modules\Website\Queries;

use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\PostKind;
use App\Modules\Website\PublishStatus;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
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

    public function __construct(private SchoolClock $clock) {}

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

    /**
     * The published events not yet over: their last day (the end, else the start) is today or later, by the school's
     * own day (SchoolClock), never UTC's (Review Focus 4). The earliest start first; $limit of them (the home page's
     * column, W9), or all.
     *
     * @return Collection<int, WebsiteEvent>
     */
    public function upcomingEvents(?int $limit = null): Collection
    {
        $today = $this->today();

        return $this->publishedEvents()
            ->where(fn (Builder $query) => $query->where('ends_on', '>=', $today)
                ->orWhere(fn (Builder $query) => $query->whereNull('ends_on')->where('starts_on', '>=', $today)))
            ->orderBy('starts_on')
            ->orderByRaw('starts_at asc nulls first')
            ->orderBy('id')
            ->when($limit !== null, fn (Builder $query) => $query->limit((int) $limit))
            ->get();
    }

    /**
     * The published events whose last day is before today (the school's day), the latest last day first, each with
     * its public photos (cover first, then in order).
     *
     * @return Collection<int, WebsiteEvent>
     */
    public function pastEvents(): Collection
    {
        $today = $this->today();

        return $this->publishedEvents()
            ->where(fn (Builder $query) => $query->where('ends_on', '<', $today)
                ->orWhere(fn (Builder $query) => $query->whereNull('ends_on')->where('starts_on', '<', $today)))
            ->with(['photos' => fn (HasMany $query) => self::publicPhotos($query)])
            ->orderByRaw('coalesce(ends_on, starts_on) desc')
            ->orderByDesc('starts_on')
            ->orderBy('id')
            ->get();
    }

    /** The published event whose slug is $slug, with its public photos (cover first); null for a draft or none. */
    public function event(string $slug): ?WebsiteEvent
    {
        return $this->publishedEvents()
            ->where('slug', $slug)
            ->with(['photos' => fn (HasMany $query) => self::publicPhotos($query)])
            ->first();
    }

    /**
     * An event's photos as its pages show them: the cover first, then by position. Public: only those whose copies
     * are written (the staff preview loads them all, through the same order).
     *
     * @template TRelation of HasMany
     *
     * @param  TRelation  $query
     * @return TRelation
     */
    public static function publicPhotos(HasMany $query, bool $onlyPublic = true): HasMany
    {
        if ($onlyPublic) {
            $query->where('public', true)->whereNotNull('public_at');
        }

        return $query->orderByDesc('is_cover')->orderBy('position')->orderBy('id');
    }

    /** @return Builder<WebsiteEvent> */
    private function publishedEvents(): Builder
    {
        return WebsiteEvent::query()->where('status', PublishStatus::Published);
    }

    /** Today in the current school, as Y-m-d. */
    private function today(): string
    {
        return $this->clock->today()->toDateString();
    }
}
