<?php

declare(strict_types=1);

namespace App\Modules\Website\Site;

/**
 * The address of a public site's own file under public/website-assets (its stylesheet, its script), with a version
 * taken from the file's content (`?v=` and a short hash), so a returning visitor's browser fetches the file again once
 * it changes rather than keeping an old copy from its cache (followups M9, WR108). Each file is hashed once per
 * process; a file that is not there is linked without a version rather than failing the page.
 */
final class SiteAssets
{
    /** @var array<string, string> each file's `?v=` suffix (empty for a missing file), by its path under website-assets */
    private static array $versions = [];

    /** $path (under public/website-assets, e.g. `css/styles.css`) as asset() writes it, with its version. */
    public static function url(string $path): string
    {
        $file = public_path('website-assets/'.$path);
        self::$versions[$path] ??= is_file($file) ? '?v='.substr((string) hash_file('xxh3', $file), 0, 12) : '';

        return asset('website-assets/'.$path).self::$versions[$path];
    }
}
