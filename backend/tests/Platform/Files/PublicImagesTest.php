<?php

declare(strict_types=1);

use App\Platform\Files\FileStore;
use App\Platform\Files\PublicImages;
use App\Platform\Tenancy\Models\School;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Pdf;

/**
 * The public photo area (ARCHITECTURE 8.1, website photos): only PublicImages writes there, only resized, re-encoded
 * copies of a website photo, at schools/{school_id}/website/{photo_id}/{width}.{ext}. Both disks are fresh fakes in
 * every test (tests/Pest.php).
 */
afterEach(function (): void {
    ActsInSchool::none();
});

/**
 * A picture made by GD, $width by $height, in $format (jpeg or png).
 *
 * @param  int<1, max>  $width
 * @param  int<1, max>  $height
 */
function publicImagesPicture(int $width, int $height, string $format = 'jpeg'): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, (int) imagecolorallocate($image, 3, 198, 246));
    ob_start();
    $format === 'png' ? imagepng($image) : imagejpeg($image);

    return (string) ob_get_clean();
}

function publicDisk(): Filesystem
{
    return Storage::disk(config()->string('files.public_disk'));
}

it('writes three widths of a website photo and never upscales', function (): void {
    $school = ActsInSchool::as(School::factory()->create());
    $store = app(FileStore::class);
    $wide = $store->putImage(UploadedFile::fake()->createWithContent('wide.jpg', publicImagesPicture(2000, 1000)), 'website');
    $narrow = $store->putImage(UploadedFile::fake()->createWithContent('narrow.png', publicImagesPicture(700, 350, 'png')), 'website');
    $wideId = (string) Str::uuid7();
    $narrowId = (string) Str::uuid7();

    app(PublicImages::class)->put($wide, $wideId);
    app(PublicImages::class)->put($narrow, $narrowId);

    expect(PublicImages::WIDTHS)->toBe([480, 960, 1600]);
    foreach (PublicImages::WIDTHS as $width) {
        $widePath = "schools/{$school->id}/website/{$wideId}/{$width}.jpg";
        $narrowPath = "schools/{$school->id}/website/{$narrowId}/{$width}.png";
        publicDisk()->assertExists([$widePath, $narrowPath]);

        $wideSize = getimagesizefromstring((string) publicDisk()->get($widePath));
        $narrowSize = getimagesizefromstring((string) publicDisk()->get($narrowPath));
        expect($wideSize)->not->toBeFalse()->and($narrowSize)->not->toBeFalse();
        assert($wideSize !== false && $narrowSize !== false);
        // Resized to the width, the height in proportion; never wider than the original.
        expect([$wideSize[0], $wideSize[1], $wideSize['mime']])->toBe([$width, intdiv($width, 2), 'image/jpeg'])
            ->and([$narrowSize[0], $narrowSize['mime']])->toBe([min($width, 700), 'image/png']);
    }

    // Long-cached at a permanent address (the bucket's adapter takes CacheControl; the local fake cannot show it).
    expect(PublicImages::WRITE_OPTIONS)->toBe(['visibility' => 'public', 'CacheControl' => 'public, max-age=31536000, immutable']);
    // Nothing else was written there, and the private originals are still only on the private disk.
    expect(publicDisk()->allFiles())->toHaveCount(6);
});

it('refuses a PDF, another school\'s file, and a file stored under another module', function (): void {
    [$a, $b] = twoSchools();
    ActsInSchool::as($b);
    $other = app(FileStore::class)->putImage(UploadedFile::fake()->createWithContent('b.jpg', publicImagesPicture(40, 30)), 'website');
    ActsInSchool::none();

    ActsInSchool::as($a);
    $pdf = app(FileStore::class)->putUpload(UploadedFile::fake()->createWithContent('a.pdf', Pdf::bytes()), 'website');
    $fees = app(FileStore::class)->putImage(UploadedFile::fake()->createWithContent('a.jpg', publicImagesPicture(40, 30)), 'fees');

    foreach ([$pdf, $other, $fees] as $file) {
        expect(fn () => app(PublicImages::class)->put($file, (string) Str::uuid7()))->toThrow(LogicException::class);
    }

    expect(publicDisk()->allFiles())->toBe([]);
});

it('deletes every width of a photo', function (): void {
    $school = ActsInSchool::as(School::factory()->create());
    $file = app(FileStore::class)->putImage(UploadedFile::fake()->createWithContent('a.jpg', publicImagesPicture(1000, 500)), 'website');
    $id = (string) Str::uuid7();
    $kept = (string) Str::uuid7();
    app(PublicImages::class)->put($file, $id);
    app(PublicImages::class)->put($file, $kept);

    app(PublicImages::class)->delete($school->id, $id);

    foreach (PublicImages::WIDTHS as $width) {
        publicDisk()->assertMissing("schools/{$school->id}/website/{$id}/{$width}.jpg");
        publicDisk()->assertExists("schools/{$school->id}/website/{$kept}/{$width}.jpg");
    }
    // Only a photo's own folder: an id that is not one never widens what is deleted.
    expect(fn () => app(PublicImages::class)->delete($school->id, ''))->toThrow(LogicException::class)
        ->and(fn () => app(PublicImages::class)->delete($school->id, '../'.$kept))->toThrow(LogicException::class)
        ->and(fn () => app(PublicImages::class)->delete((string) Str::uuid7(), $kept))->toThrow(LogicException::class);
    expect(publicDisk()->allFiles())->toHaveCount(3);
});

it('builds an address only from its own parts: ids, a width it writes and an extension it stores', function (): void {
    $school = ActsInSchool::as(School::factory()->create());
    $id = (string) Str::uuid7();

    expect(app(PublicImages::class)->url($school->id, $id, 960, 'jpg'))->toBe(config()->string('app.url')."/website-media/schools/{$school->id}/website/{$id}/960.jpg");

    foreach ([
        [$school->id, $id, 961, 'jpg'],
        [$school->id, $id, 960, "jpg')"],
        [$school->id, $id, 960, 'pdf'],
        [$school->id, "x'),url('y", 960, 'jpg'],
        ['..', $id, 960, 'jpg'],
    ] as [$schoolId, $photoId, $width, $extension]) {
        expect(fn () => app(PublicImages::class)->url($schoolId, $photoId, $width, $extension))->toThrow(LogicException::class);
    }
});
