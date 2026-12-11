<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Website\Models\WebsitePhoto;
use App\Platform\Files\PublicImages;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use LogicException;

/**
 * The public website for its tests (plan, Global Constraints, "Both addresses"): a school with its own domain and the
 * website switched on, and the address of one of its pages in either mode. Every public page test runs in both modes
 * with `dataset('site modes', ['host', 'slug'])` and siteUrl() (tests/Pest.php), so a 404 or a link is never right in
 * one mode only. Made-up domains only.
 */
final class Website
{
    /** The staff host the tests' requests use (APP_URL's), where `/site/{slug}` serves a school's pages. */
    public const string STAFF_HOST = 'localhost';

    /**
     * A new school whose domain is $domain (none with null), with the website switched on unless $on is false.
     * Call outside any school and transaction.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function school(?string $domain = 'hillview.test', bool $on = true, array $attributes = []): School
    {
        $school = School::factory()->create($attributes);

        if ($domain !== null) {
            $school->forceFill(['website_domain' => $domain])->save();
        }

        if ($on) {
            self::switchOn($school);
        }

        return $school;
    }

    /** Switches the website on in $school, as a starting state (past SwitchModule's rules). */
    public static function switchOn(School $school): void
    {
        app(CurrentSchool::class)->run($school, function (): void {
            SchoolModule::query()->updateOrCreate(['module_key' => 'website'], ['enabled_at' => now()]);
        });
    }

    /** A JPEG made by GD (the brand blue), uploaded as $name. */
    public static function jpeg(string $name = 'photo.jpg', int $width = 1200, int $height = 800): UploadedFile
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, (int) imagecolorallocate($image, 3, 198, 246));
        ob_start();
        imagejpeg($image);

        return UploadedFile::fake()->createWithContent($name, (string) ob_get_clean());
    }

    /** The disk website photos' public copies are written to. */
    public static function publicDisk(): Filesystem
    {
        return Storage::disk(config()->string('files.public_disk'));
    }

    /**
     * The public paths of every width of $photo.
     *
     * @return list<string>
     */
    public static function copies(WebsitePhoto $photo): array
    {
        return array_map(fn (int $width): string => "schools/{$photo->school_id}/website/{$photo->id}/{$width}.{$photo->extension}", PublicImages::WIDTHS);
    }

    /**
     * The address of $path (starting with `/`) of $school's site: on its own domain in mode `host`, under
     * `/site/{slug}` on the staff host in mode `slug`.
     */
    public static function url(School $school, string $mode, string $path): string
    {
        if (! str_starts_with($path, '/')) {
            throw new LogicException("A site path starts with a slash: [{$path}].");
        }

        return match ($mode) {
            'host' => 'http://'.($school->website_domain ?? throw new LogicException('The school has no website domain.')).$path,
            'slug' => 'http://'.self::STAFF_HOST.'/site/'.$school->slug.($path === '/' ? '' : $path),
            default => throw new LogicException("No site mode is named [{$mode}]."),
        };
    }
}
