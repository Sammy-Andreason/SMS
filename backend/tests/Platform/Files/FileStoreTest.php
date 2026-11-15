<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
use App\Platform\Files\FileRetention;
use App\Platform\Files\FileStore;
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
