<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Tenancy\Models\School;
use finfo;

/**
 * The school's logo (schools.logo_path): a file under the public directory. The one place its path is checked: a
 * path with a scheme, or one that leads out of the public directory or to no file, is no logo. Screens show it by
 * url(); a PDF embeds it by dataUri(), which also wants a PNG or JPEG.
 */
final class SchoolLogo
{
    /** The types a document embeds. */
    private const array EMBEDDED_TYPES = ['image/png', 'image/jpeg'];

    /** The logo's file on disk, or null. */
    public static function file(School $school): ?string
    {
        $path = $school->logo_path;
        if ($path === null || $path === '' || str_contains($path, '://')) {
            return null;
        }

        $public = realpath(public_path());
        $file = realpath(public_path($path));

        return $public !== false && $file !== false && str_starts_with($file, $public.DIRECTORY_SEPARATOR) && is_file($file) ? $file : null;
    }

    /** Where a page loads it from, or null. */
    public static function url(School $school): ?string
    {
        return self::file($school) === null ? null : asset((string) $school->logo_path);
    }

    /** The logo as a data URI, for a document that fetches nothing, or null when it has none or it is not a PNG or JPEG. */
    public static function dataUri(School $school): ?string
    {
        $file = self::file($school);
        $bytes = $file === null ? false : file_get_contents($file);
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        return in_array($mime, self::EMBEDDED_TYPES, true) ? "data:{$mime};base64,".base64_encode($bytes) : null;
    }
}
