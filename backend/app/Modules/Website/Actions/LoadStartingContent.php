<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\PageKey;
use App\Modules\Website\Pages\Box;
use App\Modules\Website\Pages\PageSchema;
use App\Modules\Website\Queries\WebsiteContent;
use App\Modules\Website\StartingContent\StartingContent;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Http\UploadedFile;

/**
 * Loads the school's starting content (website plan W12, StartingContent): every page's text published, the demo's
 * posts, events and albums published, Our People's groups and rows. Run by SwitchWebsiteOn the first time the website
 * is switched on, and from the start page while the website holds nothing (`Queries\WebsiteContent::isEmpty`);
 * refused otherwise (`form|website.start.has_content`). Only for the school the content belongs to (`isFor`, config
 * `sites.starting_content_school`, WR100): any other school is refused (`form|website.start.not_offered`), since the
 * content carries that school's name, contact email and people. Refused while the website is off
 * (`form|website.start.website_off`, WR101), so a load sent by hand never writes public photo copies for a switched-off
 * module; inside SwitchWebsiteOn it is on by then.
 *
 * Every row goes through the module's own Actions (so each photo through FileStore::putImage and PublicPhotos, its
 * public copies written by the queued job after commit), all in one transaction: a refusal anywhere loads nothing.
 * The photos are read (never moved) from $photoRoot, by default config `sites.starting_photos` (N28): a path the root
 * does not hold, or no root at all, leaves that photo out (N12). A file there that is not a photo refuses the load
 * with the store's message. Only a page with no saved draft and no published text is filled: a draft an editor
 * saved before the load (WebsiteContent::isEmpty counts a draft as no content) is kept, with its photos. The page
 * rows are made first (EnsurePages) and locked before the emptiness check, so two loads at once load once. Needs
 * website.manage.
 */
final readonly class LoadStartingContent
{
    public function __construct(
        private CurrentSchool $current,
        private SchoolModules $modules,
        private WebsiteContent $content,
        private EnsurePages $ensurePages,
        private SavePageDraft $savePageDraft,
        private PublishPage $publishPage,
        private SavePost $savePost,
        private PublishPost $publishPost,
        private SaveEvent $saveEvent,
        private SaveEventWriteUp $saveEventWriteUp,
        private PublishEvent $publishEvent,
        private SaveAlbum $saveAlbum,
        private UploadPhotos $uploadPhotos,
        private SavePeopleGroup $savePeopleGroup,
        private SavePerson $savePerson,
    ) {}

    /**
     * Whether the starting content is $school's to load: its slug is config `sites.starting_content_school`, read in
     * any letter case (a slug is always lower case, CreateSchool). With none named, no school's.
     */
    public static function isFor(School $school): bool
    {
        $slug = config('sites.starting_content_school');

        return is_string($slug) && trim($slug) !== '' && strtolower(trim($slug)) === $school->slug;
    }

    public function handle(?string $photoRoot = null): void
    {
        $school = $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);
        if (! $this->modules->isOn('website')) {
            throw new FieldError('form', 'website.start.website_off');
        }
        if (! self::isFor($school)) {
            throw new FieldError('form', 'website.start.not_offered');
        }
        $root = $photoRoot ?? config('sites.starting_photos');
        $root = is_string($root) && is_dir($root) ? rtrim($root, '/') : null;

        // One transaction, flattened: its hundred-odd Actions would otherwise each open a savepoint.
        Transactions::run(fn () => Transactions::flat(function () use ($root): void {
            $this->ensurePages->handle();
            WebsitePage::query()->lockForUpdate()->get();
            if (! $this->content->isEmpty()) {
                throw new FieldError('form', 'website.start.has_content');
            }

            $this->pages($root);
            $this->posts($root);
            $this->events($root);
            $this->albums($root);
            $this->people($root);
        }));
    }

    private function pages(?string $root): void
    {
        foreach (StartingContent::pages() as $key => $input) {
            $page = PageKey::from($key);
            $row = WebsitePage::query()->where('key', $page)->firstOrFail();
            // Staff work is never replaced: a page with a saved draft (or published text) keeps it, and its photos.
            if ($row->draft !== null || $row->isPublished()) {
                continue;
            }
            // Each photo box's path swapped for its file, or dropped when the root does not hold it.
            foreach (PageSchema::expanded($page, $input) as $path => $box) {
                $photo = $box->kind === Box::PHOTO ? data_get($input, $path) : null;
                if (is_array($photo) && is_string($photo['upload'] ?? null)) {
                    $photo['upload'] = $this->file($root, $photo['upload']);
                    $input = PageSchema::set($input, $path, $photo);
                }
            }

            $this->savePageDraft->handle($row, $input);
            $this->publishPage->handle($row);
        }
    }

    private function posts(?string $root): void
    {
        foreach (StartingContent::posts() as $input) {
            $post = $this->savePost->handle(null, [
                ...$input,
                'cover' => $input['cover'] === null ? null : $this->file($root, $input['cover']),
                'remove_cover' => false,
            ]);
            $this->publishPost->handle($post);
        }
    }

    private function events(?string $root): void
    {
        foreach (StartingContent::events() as $input) {
            $event = $this->saveEvent->handle(null, $input);
            if ($input['write_up'] !== '') {
                $this->saveEventWriteUp->handle($event, $input['write_up']);
            }
            $files = $this->files($root, $input['photos']);
            if ($files !== []) {
                $this->uploadPhotos->handle($files, null, $event, '');
            }
            $this->publishEvent->handle($event);
        }
    }

    private function albums(?string $root): void
    {
        foreach (StartingContent::albums() as $input) {
            $album = $this->saveAlbum->handle(null, $input['name']);
            $files = $this->files($root, $input['photos']);
            if ($files !== []) {
                $this->uploadPhotos->handle($files, $album, null, '');
            }
        }
    }

    private function people(?string $root): void
    {
        foreach (StartingContent::people() as $input) {
            $group = $this->savePeopleGroup->handle(null, $input['group']);
            foreach ($input['rows'] as $row) {
                $this->savePerson->handle(null, $group, [
                    'name' => $row['name'],
                    'role' => $row['role'],
                    'photo' => $row['photo'] === null ? null : $this->file($root, $row['photo']),
                    'remove_photo' => false,
                ]);
            }
        }
    }

    /**
     * @param  list<string>  $paths
     * @return list<UploadedFile> the files of $paths the root holds
     */
    private function files(?string $root, array $paths): array
    {
        return array_values(array_filter(array_map(fn (string $path): ?UploadedFile => $this->file($root, $path), $paths)));
    }

    /** The photo at $path under the root, read in place; null when there is no root or it holds no such file. */
    private function file(?string $root, string $path): ?UploadedFile
    {
        $file = $root === null ? null : $root.'/'.$path;

        return $file !== null && is_file($file) ? new UploadedFile($file, basename($file), test: true) : null;
    }
}
