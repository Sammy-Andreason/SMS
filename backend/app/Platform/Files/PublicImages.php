<?php

declare(strict_types=1);

namespace App\Platform\Files;

use App\Platform\Files\Models\StoredFile;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

/**
 * The public photo area (ARCHITECTURE 8.1, website photos; the owner's ruling of 2026-12-10). The only class that
 * names config('files.public_disk') (a guard rail pins it). It writes resized, re-encoded copies of a website photo
 * at permanent, cacheable addresses `schools/{school_id}/website/{photo_id}/{width}.{ext}`, one per WIDTHS, and
 * deletes them again. The caller decides when (only while the item showing the photo is published: the Website
 * module's PublicPhotos); this class decides what: only a JPEG, PNG or WebP stored by FileStore under the current
 * school's `website` module key. The original stays private on files.disk.
 *
 * Every address is built only from parts it checks (two UUIDs, a width of WIDTHS, an extension of EXTENSIONS), so it
 * never holds a quote, a parenthesis, a backslash or a space: the public photo component puts it inside CSS `url('...')`
 * in a style attribute, where HTML escaping does not protect.
 */
final readonly class PublicImages
{
    /** The widths written: phone, laptop and the lightbox's large view. */
    public const array WIDTHS = [480, 960, 1600];

    /** How every copy is written: public, and cached for a year by browsers and proxies (the address never changes). */
    public const array WRITE_OPTIONS = ['visibility' => 'public', 'CacheControl' => 'public, max-age=31536000, immutable'];

    /** The types copied: MIME => the extension of the copies (the private original's too, files.allowed). */
    public const array EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(private CurrentSchool $school, private FileStore $files, private ImageReencoder $images) {}

    /**
     * Writes every width of $source, a website photo's private original, as the copies of the photo $photoId.
     *
     * @throws LogicException a source that is not a picture, not the current school's, or not stored under its website
     */
    public function put(StoredFile $source, string $photoId): void
    {
        $school = $this->school->require();
        $extension = self::EXTENSIONS[$source->mime] ?? throw new LogicException("The file [{$source->id}] is not a picture the public area takes.");
        if ($source->school_id !== $school->id) {
            throw new LogicException("The file [{$source->id}] is not the current school's.");
        }
        if (! str_starts_with($source->path, "schools/{$school->id}/website/")) {
            throw new LogicException("The file [{$source->id}] is not a website photo.");
        }

        $bytes = $this->files->contents($source);
        $folder = self::folder($school->id, $photoId);

        foreach (self::WIDTHS as $width) {
            $path = "{$folder}/{$width}.{$extension}";
            if (! self::disk()->put($path, $this->images->resize($bytes, $source->mime, $width), self::WRITE_OPTIONS)) {
                throw new RuntimeException("The public copy [{$path}] could not be written.");
            }
        }
    }

    /**
     * The address of one copy: on a local disk built from the request's own root (`url('website-media/...')`), so on
     * a school's domain the photo loads from that domain and never shows the staff host; on a bucket, the disk's url.
     *
     * @throws LogicException any part that is not one this class writes
     */
    public function url(string $schoolId, string $photoId, int $width, string $extension): string
    {
        if (! in_array($width, self::WIDTHS, true) || ! in_array($extension, self::EXTENSIONS, true)) {
            throw new LogicException("[{$width}.{$extension}] is not a copy the public area writes.");
        }
        $path = self::folder($schoolId, $photoId)."/{$width}.{$extension}";
        $disk = config()->string('files.public_disk');

        $url = config("filesystems.disks.{$disk}.driver") === 'local'
            ? url('website-media/'.$path)
            : self::disk()->url($path);

        // Belt and braces: whatever the root or the bucket's url, nothing that can leave CSS url('...').
        if (preg_match('/[\'"()\\\\\s<>]/', $url) === 1) {
            throw new LogicException('A public photo address holds a character it may not.');
        }

        return $url;
    }

    /** Deletes every copy of the photo $photoId (its whole folder) of the current school. */
    public function delete(string $schoolId, string $photoId): void
    {
        if ($schoolId !== $this->school->require()->id) {
            throw new LogicException("The school [{$schoolId}] is not the current school.");
        }

        self::disk()->deleteDirectory(self::folder($schoolId, $photoId));
    }

    /** `schools/{school_id}/website/{photo_id}`, each id checked to be a UUID (never a path of its own). */
    private static function folder(string $schoolId, string $photoId): string
    {
        if (! Str::isUuid($schoolId) || ! Str::isUuid($photoId)) {
            throw new LogicException('A public photo folder is named by two UUIDs.');
        }

        return 'schools/'.strtolower($schoolId).'/website/'.strtolower($photoId);
    }

    private static function disk(): Filesystem
    {
        return Storage::disk(config()->string('files.public_disk'));
    }
}
