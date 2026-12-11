<?php

declare(strict_types=1);

namespace App\Modules\Website\Queries;

use App\Modules\Website\Models\WebsiteAlbum;
use App\Modules\Website\Models\WebsiteEvent;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsitePeopleGroup;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Models\WebsitePost;
use App\Modules\Website\PageKey;
use App\Modules\Website\Pages\PageContent;
use App\Modules\Website\Pages\PageSchema;
use App\Modules\Website\PostKind;
use App\Modules\Website\PublishStatus;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The only class the public website's controllers read through (website plan, Global Constraints, "Public reads"; an
 * architecture rule pins it): every method returns published rows of the current school only, under RLS. Drafts are
 * read only by the staff preview routes, under website.manage.
 */
final readonly class PublicSite
{
    /** News & Updates posts a page (plan N19). */
    public const int POSTS_PER_PAGE = 10;

    public function __construct(private SchoolClock $clock) {}

    /**
     * The published text of the page $key (W9), with the photos it shows whose public copies are written (one
     * query). A page with no row (the website switched on from the Settings modules screen, before anyone opened the
     * Pages list) reads as empty, so every page still renders, its sections left out.
     */
    public function page(PageKey $key): PageContent
    {
        $content = array_replace_recursive(PageSchema::blank($key), WebsitePage::query()->where('key', $key)->first()->published ?? []);
        $ids = array_values(PageSchema::photoIds($key, $content));

        return PageContent::of($content, $ids === [] ? [] : WebsitePhoto::query()->whereKey($ids)->where('public', true)->whereNotNull('public_at')->get());
    }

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
     * An event's public photos as its pages show them (and an album's, to find its cover: albumCovers()): only those
     * whose copies are written, the cover first, then by position (WebsitePhoto::coverFirst).
     *
     * @param  HasMany<WebsitePhoto, covariant Model>  $query
     */
    private static function publicPhotos(HasMany $query): void
    {
        self::onlyPublic($query)->coverFirst();
    }

    /**
     * The gallery (W8): the albums with at least one public photo, in the gallery's order, each with its public photos
     * in the album's own order (by position: the cover leads only the home page's mosaic, albumCovers()). Albums have
     * no draft; a photo is public once its copies are written.
     *
     * @return Collection<int, WebsiteAlbum>
     */
    public function albums(): Collection
    {
        return $this->albumsWithPublicPhotos()
            ->with(['photos' => fn (HasMany $query) => self::onlyPublic($query)->orderBy('position')->orderBy('id')])
            ->get();
    }

    /**
     * The home page's mosaic (W9): the first $count albums in the gallery's order that have a public photo, each as its
     * cover, else (no cover chosen, or the cover not public) its first public photo by position, with its album.
     *
     * @return Collection<int, WebsitePhoto>
     */
    public function albumCovers(int $count): Collection
    {
        $albums = $this->albumsWithPublicPhotos()
            ->limit(max(0, $count))
            ->with(['photos' => fn (HasMany $query) => self::publicPhotos($query)])
            ->get();

        return new Collection($albums->map(function (WebsiteAlbum $album): ?WebsitePhoto {
            $cover = $album->photos->first();
            $cover?->setRelation('album', $album);

            return $cover;
        })->filter()->values()->all());
    }

    /** @return Builder<WebsiteAlbum> the albums with a public photo, in the gallery's order */
    private function albumsWithPublicPhotos(): Builder
    {
        return WebsiteAlbum::query()
            ->whereHas('photos', fn (Builder $query) => $query->where('public', true)->whereNotNull('public_at'))
            ->orderBy('position')
            ->orderBy('id');
    }

    /**
     * Only the photos whose public copies are written.
     *
     * @template TRelation of HasMany
     *
     * @param  TRelation  $query
     * @return TRelation
     */
    private static function onlyPublic(HasMany $query): HasMany
    {
        $query->where('public', true)->whereNotNull('public_at');

        return $query;
    }

    /**
     * Our People on the About page (W10): the groups in order, each with its people who have a name, in order, and
     * their photos; a group with no one named is left out. A person without a name is hidden from the public. A photo
     * shows only once its public copies are written (PhotoUrls::public).
     *
     * @return Collection<int, WebsitePeopleGroup>
     */
    public function peopleGroups(): Collection
    {
        $named = fn (Builder|HasMany $query) => $query->whereNotNull('name');

        return WebsitePeopleGroup::query()
            ->whereHas('people', $named)
            ->with(['people' => fn (HasMany $query) => $named($query)->with('photo')->orderBy('position')->orderBy('id')])
            ->orderBy('position')
            ->orderBy('id')
            ->get();
    }

    /**
     * The sitemap's dates (W12): when each page's text was last published, by PageKey value; a page never published
     * (or with no row) is left out.
     *
     * @return array<string, CarbonImmutable>
     */
    public function pagesPublishedAt(): array
    {
        $dates = [];
        foreach (WebsitePage::query()->whereNotNull('published_at')->get(['key', 'published_at']) as $page) {
            if ($page->published_at !== null) {
                $dates[$page->key->value] = $page->published_at;
            }
        }

        return $dates;
    }

    /**
     * Every published post's and event's address and last change (W12's sitemap): posts as News & Updates orders them,
     * events by their first day, the latest first.
     *
     * @return array{posts: Collection<int, WebsitePost>, events: Collection<int, WebsiteEvent>}
     */
    public function sitemapItems(): array
    {
        return [
            'posts' => WebsitePost::query()->where('status', PublishStatus::Published)
                ->orderByDesc('shown_on')->orderByDesc('published_at')->orderByDesc('id')->get(['id', 'slug', 'updated_at']),
            'events' => $this->publishedEvents()->orderByDesc('starts_on')->orderBy('id')->get(['id', 'slug', 'updated_at']),
        ];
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
