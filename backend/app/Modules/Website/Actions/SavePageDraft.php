<?php

declare(strict_types=1);

namespace App\Modules\Website\Actions;

use App\Modules\Website\Models\WebsitePage;
use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\Pages\Box;
use App\Modules\Website\Pages\PageContent;
use App\Modules\Website\Pages\PageSchema;
use App\Modules\Website\WebsitePermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Http\UploadedFile;

/**
 * Saves a page's text as its draft (website plan W9): visitors keep seeing the published text; the staff preview shows
 * the draft. $input has the page's shape (PageSchema: a box left out is blank), each box checked (PageContent::
 * validated, refused in words on the box's path).
 *
 * A photo box is `{id, alt}`, plus `upload` (an UploadedFile) for a new photo: stored through UploadPhoto (private,
 * never public until the page is published), its alt the typed one, else the section's heading, else the page's
 * name; the box then holds it. An id may only be one the page holds already (in its published text or its draft):
 * a page never takes another page's, an album's, an event's or a post's photo (`website.pages.photo_unknown`), so
 * PublishPage and DiscardPageDraft only ever withdraw or delete this page's own photos. A photo that was only in the
 * previous draft and is in neither the new draft nor the published text is deleted (DeletePhoto; its stored original
 * stays).
 *
 * Everything but the uploads is checked before the page's row is locked; under the lock, the uploads are stored and
 * the whole text checked again. Needs website.manage.
 */
final readonly class SavePageDraft
{
    public function __construct(private CurrentSchool $current, private UploadPhoto $uploadPhoto, private DeletePhoto $deletePhoto) {}

    /**
     * @param  array<array-key, mixed>  $input
     */
    public function handle(WebsitePage $page, array $input): WebsitePage
    {
        $this->current->require();
        AccessContext::require(WebsitePermission::MANAGE);

        [$input, $uploads] = $this->takeUploads($page, $input);
        // Every box but the new photos, before any lock or image work.
        $precheck = $input;
        foreach (array_keys($uploads) as $path) {
            $precheck = PageSchema::set($precheck, $path.'.id', null);
        }
        PageContent::validated($page->key, $precheck);

        return Transactions::run(function () use ($page, $input, $uploads): WebsitePage {
            $page->lockAsStored();
            $published = PageSchema::photoIds($page->key, $page->published);
            $previous = $page->draft === null ? [] : PageSchema::photoIds($page->key, $page->draft);
            $own = [...array_values($published), ...array_values($previous)];

            foreach (PageSchema::photoIds($page->key, $input) as $path => $id) {
                if (! array_key_exists($path, $uploads) && ! in_array($id, $own, true)) {
                    throw new FieldError($path, 'website.pages.photo_unknown');
                }
            }

            foreach ($uploads as $path => $file) {
                $input = PageSchema::set($input, $path.'.id', $this->upload($file, $path, $page, $input)->id);
            }

            $page->draft = PageContent::validated($page->key, $input);
            $page->save();

            $kept = [...array_values(PageSchema::photoIds($page->key, $page->draft)), ...array_values($published)];
            foreach (array_unique(array_diff($previous, $kept)) as $id) {
                $photo = WebsitePhoto::query()->find($id);
                if ($photo !== null) {
                    $this->deletePhoto->handle($photo);
                }
            }

            return $page;
        });
    }

    /**
     * $input without its `upload` entries, and the files by their photo box's path. Only a photo box may carry one.
     *
     * @param  array<array-key, mixed>  $input
     * @return array{0: array<array-key, mixed>, 1: array<string, UploadedFile>}
     */
    private function takeUploads(WebsitePage $page, array $input): array
    {
        $uploads = [];
        foreach (PageSchema::expanded($page->key, $input) as $path => $box) {
            $photo = $box->kind === Box::PHOTO ? data_get($input, $path) : null;
            if (! is_array($photo) || ! array_key_exists('upload', $photo)) {
                continue;
            }

            $file = $photo['upload'];
            unset($photo['upload']);
            $input = PageSchema::set($input, $path, $photo);
            if ($file instanceof UploadedFile) {
                $uploads[$path] = $file;
            } elseif ($file !== null) {
                throw new FieldError($path, 'files.unreadable');
            }
        }

        return [$input, $uploads];
    }

    /**
     * Stores $file for the photo box at $path: its alt the typed one, else the section's heading, else the page's name.
     *
     * @param  array<array-key, mixed>  $input
     */
    private function upload(UploadedFile $file, string $path, WebsitePage $page, array $input): WebsitePhoto
    {
        $box = PageSchema::expanded($page->key, $input)[$path];
        $alt = collect([
            data_get($input, $path.'.alt'),
            $box->altFrom === null ? null : data_get($input, PageSchema::sibling($path, $box->altFrom)),
            $page->key->label(),
        ])->map(fn (mixed $text): string => is_string($text) ? mb_substr(trim(str_replace("\n", ' ', $text)), 0, Box::MAX_ALT) : '')
            ->first(fn (string $text): bool => $text !== '');

        try {
            return $this->uploadPhoto->handle($file, (string) $alt);
        } catch (FieldError $e) {
            // The store's refusals, shown on the box (its file input).
            throw match ($e->messageKey) {
                'files.not_an_image' => new FieldError($path, 'files.not_an_image'),
                'files.too_large' => new FieldError($path, 'files.too_large'),
                'files.image_too_large' => new FieldError($path, 'files.image_too_large'),
                'files.unreadable' => new FieldError($path, 'files.unreadable'),
                default => $e,
            };
        }
    }
}
