<?php

declare(strict_types=1);

namespace App\Modules\Website\Pages;

use App\Modules\Website\Models\WebsitePhoto;
use App\Modules\Website\PageKey;
use App\Platform\Http\FieldError;

/**
 * One page's text as a page renders it (website plan W9): typed readers over its stored content, the photos it shows
 * handed in already loaded (it runs no query), and validated(), what a page's text may be (PageSchema, Box).
 *
 * A box missing from the content reads as blank; a list reads as its items that hold anything (a blank item is left
 * out); a photo whose id is not among the loaded photos (deleted, or not public on the public site) reads as none.
 */
final readonly class PageContent
{
    /**
     * @param  array<mixed>  $data
     * @param  array<string, WebsitePhoto>  $photos  by id
     */
    private function __construct(private array $data, private array $photos) {}

    /**
     * $stored with the photos it may show.
     *
     * @param  array<mixed>  $stored
     * @param  iterable<WebsitePhoto>  $photos
     */
    public static function of(array $stored, iterable $photos = []): self
    {
        $byId = [];
        foreach ($photos as $photo) {
            $byId[$photo->id] = $photo;
        }

        return new self($stored, $byId);
    }

    /** The page with every box blank. */
    public static function empty(PageKey $key): self
    {
        return new self(PageSchema::blank($key), []);
    }

    /**
     * $input as the page $key stores it: every box of the schema (a box left out is blank), each checked by its kind
     * (Box::validated), a photo's blank alt filled from its section's heading. Refused with a FieldError on the box's
     * dotted path: a box the page does not have (`website.pages.unknown_box`, at any depth), and each box's own refusal.
     *
     * @param  array<array-key, mixed>  $input
     * @return array<mixed>
     *
     * @throws FieldError
     */
    public static function validated(PageKey $key, array $input): array
    {
        $schema = PageSchema::for($key);
        self::refuseUnknown($input, $schema, '');

        $content = [];
        foreach ($schema as $path => $box) {
            $content = PageSchema::set($content, $path, $box->validated(self::at($input, $path), $path));
        }

        return PageSchema::withAltDefaults($schema, $content);
    }

    /** The words of the text or line box at $path ('' when blank). */
    public function text(string $path): string
    {
        $value = data_get($this->data, $path);

        return is_string($value) ? $value : '';
    }

    /** The stored HTML of the safe box at $path ('' when blank): shown only through the safe-text component. */
    public function html(string $path): string
    {
        $value = data_get($this->data, $path.'.html');

        return is_string($value) ? $value : '';
    }

    /** The photo of the photo box at $path, or null for none (or one not loaded). */
    public function photo(string $path): ?WebsitePhoto
    {
        $id = data_get($this->data, $path.'.id');

        return is_string($id) ? $this->photos[$id] ?? null : null;
    }

    /** The description of the photo box at $path. */
    public function alt(string $path): string
    {
        return $this->text($path.'.alt');
    }

    /** The flag box at $path. */
    public function flag(string $path): bool
    {
        return data_get($this->data, $path) === true;
    }

    /**
     * The items of the list at $path that hold anything, in order, each read as content of its own.
     *
     * @return list<self>
     */
    public function items(string $path): array
    {
        $items = data_get($this->data, $path);
        if (! is_array($items)) {
            return [];
        }

        $filled = [];
        foreach ($items as $item) {
            if (is_array($item) && self::holdsAnything($item)) {
                $filled[] = new self($item, $this->photos);
            }
        }

        return $filled;
    }

    /** Whether any of $paths holds anything (words, a photo, a ticked flag, a list item). */
    public function filled(string ...$paths): bool
    {
        foreach ($paths as $path) {
            if (self::holdsAnything(data_get($this->data, $path))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The map's embed address for the place box at $path: built here from the place's name only (Review Focus 1),
     * never from an address anyone typed; null for none.
     */
    public function mapEmbed(string $path): ?string
    {
        $place = $this->text($path);

        return $place === '' ? null : 'https://www.google.com/maps?q='.urlencode($place).'&output=embed';
    }

    /** @return array<mixed> the content as stored */
    public function data(): array
    {
        return $this->data;
    }

    private static function holdsAnything(mixed $value): bool
    {
        if (is_array($value)) {
            // A safe box's HTML follows its source; a photo's alt alone is nothing to show.
            if (array_key_exists('alt', $value) && array_key_exists('id', $value)) {
                return is_string($value['id']) && $value['id'] !== '';
            }
            if (array_key_exists('source', $value) && array_key_exists('html', $value)) {
                return is_string($value['html']) && $value['html'] !== '';
            }

            return array_any($value, fn (mixed $each): bool => self::holdsAnything($each));
        }

        return $value === true || (is_string($value) && $value !== '');
    }

    /**
     * The value at the dotted $path of $input, or null where any part of it is missing.
     *
     * @param  array<mixed>  $input
     */
    private static function at(array $input, string $path): mixed
    {
        $value = $input;
        foreach (explode('.', $path) as $part) {
            if (! is_array($value) || ! array_key_exists($part, $value)) {
                return null;
            }
            $value = $value[$part];
        }

        return $value;
    }

    /**
     * Refuses any key of $input that is neither a box of $schema nor a section holding one.
     *
     * @param  array<array-key, mixed>  $input
     * @param  array<string, Box>  $schema
     */
    private static function refuseUnknown(array $input, array $schema, string $prefix): void
    {
        foreach ($input as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            // A dot inside one key would name a box path that is never read from it (`['hero.headline' => ...]`).
            $dotted = str_contains((string) $key, '.');
            if (isset($schema[$path]) && ! $dotted) {
                continue;
            }

            $holdsBoxes = array_any(array_keys($schema), fn (string $box): bool => str_starts_with($box, $path.'.'));
            if ($dotted || ! $holdsBoxes || ! is_array($value)) {
                throw new FieldError($path, 'website.pages.unknown_box');
            }
            self::refuseUnknown($value, $schema, $path);
        }
    }
}
