<?php

declare(strict_types=1);

namespace App\Modules\Website\Livewire\Pages;

use App\Modules\Website\Actions\DiscardPageDraft;
use App\Modules\Website\Actions\PublishPage;
use App\Modules\Website\Actions\RetryPublicPhoto;
use App\Modules\Website\Actions\SavePageDraft;
use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\PageKey;
use App\Modules\Website\Pages\Box;
use App\Modules\Website\Pages\PageSchema;
use App\Modules\Website\Photos\PhotoUrls;
use App\Modules\Website\Site\SiteContext;
use App\Modules\Website\Site\SiteUrls;
use App\Modules\Website\WebsitePermission;
use App\Platform\Files\PublicImages;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * `/website/pages/{page}`: one page's text as filled-in boxes, section by section (website plan W9), laid out from
 * its schema (PageSchema): one form for every page. It edits the draft (else the published text): Save draft keeps
 * it for the preview only; Publish saves what is on screen and publishes it at once; Discard (confirmed) throws the
 * draft away and shows the published text again. A photo box takes a new photo (stored on save, public only once
 * published) and its description, which when left blank is the section's heading; a published photo whose public
 * copies were never written is marked, with "Try again". Lists add, remove and move items within their limits. It
 * links to the preview and, once published, to the page on the site. Every write re-checks website.manage first.
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission, WithFileUploads;

    /** Every method the screen writes through (ScreenPermissionsTest's form walk calls each with no arguments). */
    public const array SUBMITS = ['saveDraft', 'publish', 'discard', 'retryPhoto'];

    #[Locked]
    public string $recordId = '';

    /** @var array<mixed> the page's text as the boxes hold it (a safe box as its source) */
    public array $content = [];

    /** @var array<string, mixed> a new photo for a photo box, by its path with `_` for `.` (uploadKey()) */
    public array $uploads = [];

    /** Whether the discard of the draft is being confirmed. */
    public bool $discarding = false;

    public function mount(WebsitePage $page): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);

        $this->recordId = $page->id;
        $this->show($page);
    }

    public function saveDraft(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $page = $this->page();

        $saved = $this->handleFieldErrors(fn (): WebsitePage => app(SavePageDraft::class)->handle($page, $this->input($page->key)), fields: fn (): array => $this->fieldMap($page->key));
        if ($saved !== null) {
            $this->show($saved);
            $this->showSaved(__('website.pages.saved'));
        }
    }

    /** Publishes what is on screen: saved as the draft, then published (one step for the editor). */
    public function publish(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $page = $this->page();

        $published = $this->attempt(function () use ($page): void {
            app(PublishPage::class)->handle(app(SavePageDraft::class)->handle($page, $this->input($page->key)));
        }, fields: fn (): array => $this->fieldMap($page->key));
        if ($published) {
            $this->show($page->refresh());
            $this->showSaved(__('website.pages.published'));
        }
    }

    public function askDiscard(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $this->discarding = true;
    }

    public function cancelDiscard(): void
    {
        $this->discarding = false;
    }

    /** Throws the draft away (DiscardPageDraft) and shows the published text again. */
    public function discard(): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $page = $this->page();
        $this->discarding = false;

        if ($this->attempt(fn () => app(DiscardPageDraft::class)->handle($page))) {
            $this->show($page->refresh());
            $this->showSaved(__('website.pages.discarded'));
        }
    }

    /**
     * Queues again the public copies of the photo the published text shows in the box at $path (RetryPublicPhoto).
     * Only a photo of this page's published text is found.
     */
    public function retryPhoto(string $path = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $page = $this->page();
        $id = PageSchema::photoIds($page->key, $page->published)[$path] ?? throw new ModelNotFoundException;
        $photo = WebsitePhoto::query()->findOrFail($id);

        if ($this->attempt(fn () => app(RetryPublicPhoto::class)->handle($photo), fields: ['photo' => 'formError'])) {
            $this->showSaved(__('website.photo_panel.retried'));
        }
    }

    /** Takes the photo out of the box at $path (on screen; saved with the draft). */
    public function removePhoto(string $path = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        if ($this->boxAt($path)?->kind === Box::PHOTO) {
            $this->content = PageSchema::set($this->content, $path.'.id', null);
            $this->uploads[self::uploadKey($path)] = null;
        }
    }

    /** Adds a blank item at the end of the list at $path, within its limit (on screen). */
    public function addItem(string $path = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $box = $this->boxAt($path);
        $items = data_get($this->content, $path);
        if ($box?->kind === Box::LIST && is_array($items) && count($items) < $box->max) {
            $items[] = self::forForm($box->fields, $box->blankItem());
            $this->content = PageSchema::set($this->content, $path, $items);
        }
    }

    /** Removes item $index of the list at $path, above its minimum (on screen). */
    public function removeItem(string $path = '', int $index = -1): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $box = $this->boxAt($path);
        $items = data_get($this->content, $path);
        if ($box?->kind === Box::LIST && is_array($items) && count($items) > $box->min && array_key_exists($index, $items)) {
            array_splice($items, $index, 1);
            $this->replaceList($path, $items);
        }
    }

    /** Moves item $index of the list at $path one place `up` or `down` (on screen). */
    public function moveItem(string $path = '', int $index = -1, string $direction = ''): void
    {
        $this->requirePermission(WebsitePermission::MANAGE);
        $items = data_get($this->content, $path);
        $other = $index + ($direction === 'up' ? -1 : ($direction === 'down' ? 1 : 0));
        if ($this->boxAt($path)?->kind === Box::LIST && is_array($items) && $other !== $index && array_key_exists($index, $items) && array_key_exists($other, $items)) {
            [$items[$index], $items[$other]] = [$items[$other], $items[$index]];
            $this->replaceList($path, $items);
        }
    }

    /** The key a photo box's new photo is held under in $uploads. */
    public static function uploadKey(string $path): string
    {
        return str_replace('.', '_', $path);
    }

    /** @param  array<mixed>  $items */
    private function replaceList(string $path, array $items): void
    {
        $this->content = PageSchema::set($this->content, $path, array_values($items));
        // The new photos chosen for its items would land on another item: they are chosen again.
        $prefix = self::uploadKey($path).'_';
        foreach (array_keys($this->uploads) as $key) {
            if (str_starts_with((string) $key, $prefix)) {
                $this->uploads[$key] = null;
            }
        }
    }

    /**
     * Drops every chosen photo. Each is set to null, not removed, so the browser clears its file input too (Livewire
     * clears one only when its value turns null; a key that is gone leaves the chosen file showing).
     */
    private function clearUploads(): void
    {
        $this->uploads = array_map(fn (): null => null, $this->uploads);
    }

    private function boxAt(string $path): ?Box
    {
        return PageSchema::expanded($this->page()->key, $this->content)[$path] ?? null;
    }

    /** Shows $page's draft (else its published text) in the boxes, and no new photos. */
    private function show(WebsitePage $page): void
    {
        $this->content = self::forForm(PageSchema::for($page->key), array_replace_recursive(PageSchema::blank($page->key), $page->editing()));
        $this->clearUploads();
    }

    /**
     * $content with each safe box as its source only (what the editor types; the HTML is made on save).
     *
     * @param  array<string, Box>  $boxes
     * @param  array<mixed>  $content
     * @return array<mixed>
     */
    private static function forForm(array $boxes, array $content): array
    {
        foreach ($boxes as $path => $box) {
            if ($box->kind === Box::SAFE) {
                $source = data_get($content, $path.'.source');
                $content = PageSchema::set($content, $path, ['source' => is_string($source) ? $source : '']);
            } elseif ($box->kind === Box::LIST) {
                $items = data_get($content, $path);
                $content = PageSchema::set($content, $path, array_map(fn (mixed $item): array => self::forForm($box->fields, is_array($item) ? $item : []), is_array($items) ? array_values($items) : []));
            }
        }

        return $content;
    }

    /**
     * What is on screen as SavePageDraft takes it: each new photo as its box's `upload`.
     *
     * @return array<mixed>
     */
    private function input(PageKey $key): array
    {
        $input = $this->content;
        foreach (PageSchema::expanded($key, $input) as $path => $box) {
            $file = $this->uploads[self::uploadKey($path)] ?? null;
            if ($box->kind === Box::PHOTO && $file instanceof UploadedFile) {
                $input = PageSchema::set($input, $path.'.upload', $file);
            }
        }

        return $input;
    }

    /**
     * Where a refusal on each box's path shows: under its field (a safe box's source, a photo box's file input); a
     * refusal of a whole list above the submit bar.
     *
     * @return array<string, string>
     */
    private function fieldMap(PageKey $key): array
    {
        $map = [];
        foreach (PageSchema::expanded($key, $this->content) as $path => $box) {
            $map[$path] = match ($box->kind) {
                Box::SAFE => 'content.'.$path.'.source',
                Box::PHOTO => 'uploads.'.self::uploadKey($path),
                Box::LIST => 'formError',
                default => 'content.'.$path,
            };
            if ($box->kind === Box::PHOTO) {
                $map[$path.'.alt'] = 'content.'.$path.'.alt';
            }
        }

        return $map;
    }

    private function page(): WebsitePage
    {
        return WebsitePage::query()->whereKey($this->recordId)->firstOrFail();
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $page = $this->page();
        $title = __('website.pages.edit', ['page' => $page->key->label()]);
        $boxes = PageSchema::expanded($page->key, $this->content);

        return view('website::livewire.pages.form', [
            'title' => $title,
            'sections' => $this->sections($page->key, $boxes),
            'photos' => $this->photoRows($page, $boxes),
            'targets' => ['' => __('website.pages.no_target'), ...array_combine(array_keys(PageSchema::TARGETS), array_map(fn (string $target): string => (string) __('website.pages.target.'.$target), array_keys(PageSchema::TARGETS)))],
            'status' => self::status($page),
            'hasDraft' => $page->draft !== null,
            // The page on the site (its public address), once published and once its page exists there.
            'siteUrl' => $page->isPublished() && SiteUrls::has($page->key->routeName()) ? (new SiteUrls(SiteContext::forPreview(app(CurrentSchool::class))))->to($page->key->routeName()) : null,
            'previewUrl' => route('website.preview.page', ['school' => $school, 'page' => $page]),
            'backUrl' => route('website.pages', ['school' => $school]),
        ])->title($title);
    }

    /** The page's state in words: not published yet, published, or published with a draft. */
    public static function status(WebsitePage $page): string
    {
        return (string) __(match (true) {
            ! $page->isPublished() => 'website.pages.status.never',
            $page->draft !== null => 'website.pages.status.changed',
            default => 'website.pages.status.published',
        });
    }

    /**
     * The boxes grouped by section, each list with its items' boxes, in the page's order.
     *
     * @param  array<string, Box>  $boxes
     * @return list<array{heading: string, entries: list<array{path: string, box: Box, items: list<array<string, Box>>}>}>
     */
    private function sections(PageKey $key, array $boxes): array
    {
        $sections = [];
        $heading = null;
        $entries = [];
        foreach (PageSchema::for($key) as $path => $box) {
            $next = (string) __(PageSchema::sectionKey($path));
            if ($heading !== null && $next !== $heading) {
                $sections[] = ['heading' => $heading, 'entries' => $entries];
                $entries = [];
            }
            $heading = $next;

            $items = [];
            $list = $box->kind === Box::LIST ? data_get($this->content, $path) : [];
            foreach (is_array($list) ? array_keys($list) : [] as $index) {
                $fields = [];
                foreach (array_keys($box->fields) as $name) {
                    $fields[$path.'.'.$index.'.'.$name] = $boxes[$path.'.'.$index.'.'.$name];
                }
                $items[] = $fields;
            }
            $entries[] = ['path' => $path, 'box' => $box, 'items' => $items];
        }
        if ($heading !== null) {
            $sections[] = ['heading' => $heading, 'entries' => $entries];
        }

        return $sections;
    }

    /**
     * Each photo box's photo as the form shows it: its thumbnail (the smallest public copy once written, else a
     * short-lived private link) and whether it should be on the site and is not (Try again).
     *
     * @param  array<string, Box>  $boxes
     * @return array<string, array{url: string, alt: string, stuck: bool}>
     */
    private function photoRows(WebsitePage $page, array $boxes): array
    {
        $ids = [];
        foreach ($boxes as $path => $box) {
            $id = $box->kind === Box::PHOTO ? data_get($this->content, $path.'.id') : null;
            if (is_string($id)) {
                $ids[$path] = $id;
            }
        }
        $photos = WebsitePhoto::query()->whereKey(array_values($ids))->with('file')->get()->keyBy('id');
        $published = PageSchema::photoIds($page->key, $page->published);
        $urls = app(PhotoUrls::class);

        $rows = [];
        foreach ($ids as $path => $id) {
            $photo = $photos->get($id);
            if ($photo instanceof WebsitePhoto) {
                $rows[$path] = [
                    'url' => $urls->public($photo, min(PublicImages::WIDTHS)) ?? $urls->preview($photo),
                    'alt' => $photo->alt,
                    'stuck' => ($published[$path] ?? null) === $id && $photo->public && $photo->public_at === null,
                ];
            }
        }

        return $rows;
    }
}
