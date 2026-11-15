<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
use App\Platform\Files\FileRetention;
use App\Platform\Files\FileStore;
use App\Platform\Files\ImageReencoder;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Files\UploadRefused;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ActsInSchool;

afterEach(function (): void {
    ActsInSchool::none();
});

/** The smallest bytes finfo reads as a PDF. */
function pdfBytes(string $body = 'receipt'): string
{
    return "%PDF-1.4\n% {$body}\n%%EOF\n";
}

/** A real JPEG made by GD, with a comment segment carrying $marker spliced in after its start marker. */
/**
 * @param  int<1, max>  $width
 * @param  int<1, max>  $height
 */
function jpegWithComment(string $marker, int $width = 40, int $height = 30): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, (int) imagecolorallocate($image, 0, 196, 248));
    ob_start();
    imagejpeg($image);
    $jpeg = (string) ob_get_clean();

    $comment = "\xFF\xFE".pack('n', strlen($marker) + 2).$marker;

    return substr($jpeg, 0, 2).$comment.substr($jpeg, 2);
}

function upload(string $name, string $bytes): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $bytes);
}

it('stores a file under the school prefix and records its hash', function (): void {
    $school = ActsInSchool::as(School::factory()->create());
    $user = ActsInSchool::userWithRole($school, Role::Accountant);
    Auth::guard('web')->setUser($user);
    $bytes = pdfBytes();

    $file = app(FileStore::class)->putUpload(upload('Bank slip.pdf', $bytes), 'fees');

    $year = app(SchoolClock::class)->today()->format('Y');
    expect($file->path)->toBe("schools/{$school->id}/fees/{$year}/{$file->id}.pdf")
        ->and($file->school_id)->toBe($school->id)
        ->and($file->disk)->toBe(config('files.disk'))
        ->and($file->mime)->toBe('application/pdf')
        ->and($file->size_bytes)->toBe(strlen($bytes))
        ->and($file->sha256)->toBe(hash('sha256', $bytes))
        ->and($file->original_name)->toBe('Bank slip.pdf')
        ->and($file->uploaded_by_user_id)->toBe($user->id)
        ->and($file->retention)->toBe(FileRetention::Keep)
        ->and($file->scanned_at)->toBeNull();

    Storage::disk(config()->string('files.disk'))->assertExists($file->path);
    expect(app(FileStore::class)->contents($file))->toBe($bytes)
        ->and(StoredFile::query()->whereKey($file->id)->exists())->toBeTrue();
});

it('stores a generated document with no uploader, and refuses a type it has no extension for', function (): void {
    $school = ActsInSchool::as(School::factory()->create());

    $file = app(FileStore::class)->putGenerated(pdfBytes('generated'), 'fees', 'application/pdf', 'Receipt R-0001.pdf');

    expect($file->path)->toStartWith("schools/{$school->id}/fees/")->toEndWith('.pdf')
        ->and($file->uploaded_by_user_id)->toBeNull()
        ->and($file->original_name)->toBe('Receipt R-0001.pdf')
        ->and(app(FileStore::class)->contents($file))->toBe(pdfBytes('generated'));

    expect(fn () => app(FileStore::class)->putGenerated('x', 'fees', 'text/html', 'x.html'))->toThrow(LogicException::class);
    expect(fn () => app(FileStore::class)->putGenerated(pdfBytes(), '../fees', 'application/pdf', 'x.pdf'))->toThrow(LogicException::class);
});

it('an upload over the size limit is refused', function (): void {
    ActsInSchool::as(School::factory()->create());
    config(['files.max_upload_bytes' => 100]);

    $refused = null;
    try {
        app(FileStore::class)->putUpload(upload('big.pdf', pdfBytes(str_repeat('x', 200))), 'fees');
    } catch (UploadRefused $e) {
        $refused = $e;
    }

    expect($refused)->toBeInstanceOf(FieldError::class)
        ->and($refused?->field)->toBe('file')
        ->and($refused?->messageKey)->toBe('files.too_large')
        ->and(__('files.too_large'))->not->toBe('files.too_large')
        ->and(StoredFile::query()->count())->toBe(0)
        ->and(Storage::disk(config()->string('files.disk'))->allFiles())->toBe([]);
});

it('refuses a file whose content is not an allowed type, whatever its name', function (string $name, string $bytes): void {
    ActsInSchool::as(School::factory()->create());

    expect(fn () => app(FileStore::class)->putUpload(upload($name, $bytes), 'fees'))
        ->toThrow(UploadRefused::class, 'files.type_not_allowed');

    expect(StoredFile::query()->count())->toBe(0)
        ->and(__('files.type_not_allowed'))->not->toBe('files.type_not_allowed');
})->with([
    'a script named as a photo' => ['photo.jpg', "<?php echo 'hi';"],
    'html named as a pdf' => ['receipt.pdf', '<html><script>alert(1)</script></html>'],
    'an svg' => ['logo.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
    'a gif, not on the list' => ['anim.gif', "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;"],
    'empty' => ['empty.pdf', ''],
]);

it('re-encodes an image and drops its metadata', function (): void {
    $school = ActsInSchool::as(School::factory()->create());
    $bytes = jpegWithComment('GPS-27.4728N-89.6390E');

    $file = app(FileStore::class)->putUpload(upload('IMG_0001.JPG', $bytes), 'fees');

    $stored = app(FileStore::class)->contents($file);
    expect($bytes)->toContain('GPS-27.4728N')
        ->and($stored)->not->toContain('GPS-27.4728N')
        ->and($stored)->not->toBe($bytes)
        ->and($file->mime)->toBe('image/jpeg')
        ->and($file->path)->toEndWith('.jpg')
        ->and($file->path)->toStartWith("schools/{$school->id}/")
        ->and($file->sha256)->toBe(hash('sha256', $stored))
        ->and($file->size_bytes)->toBe(strlen($stored));

    $size = getimagesizefromstring($stored);
    expect($size[0] ?? null)->toBe(40)->and($size[1] ?? null)->toBe(30);
});

it('keeps the transparency of a PNG it re-encodes', function (): void {
    ActsInSchool::as(School::factory()->create());
    $image = imagecreatetruecolor(4, 4);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
    ob_start();
    imagepng($image);

    $file = app(FileStore::class)->putUpload(upload('logo.png', (string) ob_get_clean()), 'school');

    $stored = imagecreatefromstring(app(FileStore::class)->contents($file));
    expect($file->mime)->toBe('image/png')->and($stored)->toBeInstanceOf(GdImage::class);
    $pixel = $stored instanceof GdImage ? imagecolorat($stored, 1, 1) : false;
    expect($stored instanceof GdImage && is_int($pixel) ? imagecolorsforindex($stored, $pixel)['alpha'] : null)->toBe(127);
});

it('refuses an image that would decode into more pixels than the limit', function (): void {
    ActsInSchool::as(School::factory()->create());
    config(['files.max_image_pixels' => 100]);

    expect(fn () => app(FileStore::class)->putUpload(upload('huge.jpg', jpegWithComment('x', 20, 20)), 'fees'))
        ->toThrow(UploadRefused::class, 'files.image_too_large');
    expect(__('files.image_too_large'))->not->toBe('files.image_too_large');
});

it('keeps a slash or a control character out of the stored original name', function (): void {
    ActsInSchool::as(School::factory()->create());

    $file = app(FileStore::class)->putGenerated(pdfBytes(), 'fees', 'application/pdf', "../a/b\0\r\nslip.pdf");

    expect($file->original_name)->toBe('.._a_bslip.pdf');
});

it('lets sms_app insert files rows but never update or delete them', function (): void {
    ActsInSchool::as(School::factory()->create());
    $file = app(FileStore::class)->putGenerated(pdfBytes(), 'fees', 'application/pdf', 'r.pdf');

    foreach (['update files set original_name = ?', 'delete from files where original_name <> ?'] as $sql) {
        expect(fn () => DB::transaction(fn () => DB::statement($sql, ['tampered'])))
            ->toThrow(QueryException::class, 'permission denied');
    }

    expect(StoredFile::query()->whereKey($file->id)->value('original_name'))->toBe('r.pdf');
});

it('names a stored file by its stored type, never the extension it was uploaded with', function (string $uploaded, string $stored): void {
    ActsInSchool::as(School::factory()->create());

    $file = app(FileStore::class)->putUpload(upload($uploaded, pdfBytes()), 'fees');

    expect($file->original_name)->toBe($stored)->and($file->path)->toEndWith('.pdf');
})->with([
    'a PDF uploaded as html' => ['slip.html', 'slip.pdf'],
    'an RTL override hiding the real extension' => ["invoice\u{202E}fdp.exe", 'invoicefdp.pdf'],
    'other format characters' => ["re\u{200B}ce\u{2066}ipt.pdf", 'receipt.pdf'],
    'no extension' => ['scan', 'scan.pdf'],
    'only an extension' => ['.pdf', 'file.pdf'],
]);

/**
 * A GD-made JPEG, left half red and right half blue, with an EXIF APP1 segment holding only the Orientation tag.
 *
 * @param  int<1, max>  $width
 * @param  int<1, max>  $height
 */
function jpegWithOrientation(int $orientation, int $width = 40, int $height = 30): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, intdiv($width, 2) - 1, $height - 1, (int) imagecolorallocate($image, 255, 0, 0));
    imagefilledrectangle($image, intdiv($width, 2), 0, $width - 1, $height - 1, (int) imagecolorallocate($image, 0, 0, 255));
    ob_start();
    imagejpeg($image, null, 95);
    $jpeg = (string) ob_get_clean();

    // TIFF header (big-endian), one IFD entry: 0x0112 Orientation, SHORT, count 1, the value, then no next IFD.
    $tiff = "MM\x00\x2A\x00\x00\x00\x08"."\x00\x01"."\x01\x12\x00\x03\x00\x00\x00\x01".pack('n', $orientation)."\x00\x00"."\x00\x00\x00\x00";
    $app1 = "Exif\x00\x00".$tiff;

    return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($jpeg, 2);
}

/** Whether the stored image's pixel at (x, y) is mostly red (true) or mostly blue (false). */
function isRedAt(string $bytes, int $x, int $y): bool
{
    $image = imagecreatefromstring($bytes);
    $pixel = $image instanceof GdImage ? imagecolorat($image, $x, $y) : false;
    $rgb = $image instanceof GdImage && is_int($pixel) ? imagecolorsforindex($image, $pixel) : ['red' => 0, 'blue' => 0];

    return $rgb['red'] > $rgb['blue'];
}

it('turns a photo upright from its EXIF orientation before dropping the EXIF', function (): void {
    ActsInSchool::as(School::factory()->create());

    // 6: the camera was turned; shown upright, the image is rotated 90 degrees clockwise, so its left half is on top.
    $turned = app(FileStore::class)->contents(app(FileStore::class)->putUpload(upload('portrait.jpg', jpegWithOrientation(6)), 'fees'));
    $size = getimagesizefromstring($turned);
    expect([$size[0] ?? null, $size[1] ?? null])->toBe([30, 40])
        ->and(isRedAt($turned, 15, 5))->toBeTrue()
        ->and(isRedAt($turned, 15, 35))->toBeFalse()
        ->and($turned)->not->toContain('Exif');

    // 2: mirrored; shown upright, the red half is on the right.
    $mirrored = app(FileStore::class)->contents(app(FileStore::class)->putUpload(upload('selfie.jpg', jpegWithOrientation(2)), 'fees'));
    $size = getimagesizefromstring($mirrored);
    expect([$size[0] ?? null, $size[1] ?? null])->toBe([40, 30])
        ->and(isRedAt($mirrored, 35, 15))->toBeTrue()
        ->and(isRedAt($mirrored, 5, 15))->toBeFalse();
});

it('limits the pixels it decodes to what the memory limit leaves room for', function (): void {
    config(['files.max_image_pixels' => 40_000_000]);
    $headroom = ImageReencoder::HEADROOM_BYTES;

    // No memory limit, or a generous one: the configured limit.
    expect((new ImageReencoder(-1))->maxPixels())->toBe(40_000_000)
        ->and((new ImageReencoder(8 * 1024 ** 3))->maxPixels())->toBe(40_000_000);

    // A tight one: what is left after current usage and headroom, at 4 bytes a pixel times 2.5 (a rotated copy).
    $limit = memory_get_usage() + $headroom + 10_000;
    $pixels = (new ImageReencoder($limit))->maxPixels();
    expect($pixels)->toBeLessThanOrEqual(1_000)->toBeGreaterThan(0);

    // An image over that limit is refused as too large, not left to exhaust memory.
    expect(fn () => (new ImageReencoder(memory_get_usage() + $headroom + 10_000))->reencode(jpegWithComment('x', 40, 30), 'image/jpeg'))
        ->toThrow(UploadRefused::class, 'files.image_too_large');

    // Already over the limit: nothing can be decoded.
    expect((new ImageReencoder(1024))->maxPixels())->toBe(0);
});

it('reads the memory limit from php.ini in its forms', function (string $ini, int $bytes): void {
    expect(ImageReencoder::bytesOf($ini))->toBe($bytes);
})->with([
    'unlimited' => ['-1', -1],
    'megabytes' => ['256M', 256 * 1024 ** 2],
    'gigabytes' => ['1G', 1024 ** 3],
    'kilobytes' => ['512k', 512 * 1024],
    'bytes' => ['134217728', 134_217_728],
]);
