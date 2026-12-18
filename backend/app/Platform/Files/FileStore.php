<?php

declare(strict_types=1);

namespace App\Platform\Files;

use App\Platform\Files\Models\StoredFile;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * The school's private files (ARCHITECTURE 8.1). Every file is stored at schools/{school_id}/{module}/{yyyy}/{id}.{ext}
 * on config('files.disk') and recorded in `files` with its sniffed type, size and SHA-256, all of the bytes as
 * stored. Bytes are read back with contents(); a person downloads a file only through a short-lived link from
 * temporaryUrl(), which a screen mints after checking its own permission.
 *
 * Called by Actions, inside or outside their transaction. The object is written before its row: if the row's insert
 * fails the object is removed again, but if the caller's own transaction rolls back later the object stays, with
 * no row pointing at it (harmless; a sweep of unreferenced objects can clear them).
 *
 * The student import (People) still keeps its upload on the local disk, because it deletes the file once the import
 * is done or expires; it moves onto FileStore once a deletable retention class exists (FileRetention).
 */
final readonly class FileStore
{
    /** A module key as it appears in the path. */
    private const string MODULE = '/^[a-z][a-z0-9_-]{0,39}$/';

    /** @var array<array-key, mixed> MIME => extension: what an upload may be (files.allowed) */
    private array $uploadTypes;

    /** @var array<array-key, mixed> MIME => extension: what an uploaded spreadsheet may be (files.sheets) */
    private array $sheetTypes;

    /** @var array<array-key, mixed> MIME => extension: what a generated document may be (the upload types and files.generated) */
    private array $generatedTypes;

    public function __construct(private CurrentSchool $school, private SchoolClock $clock, private ImageReencoder $images)
    {
        $this->uploadTypes = config()->array('files.allowed');
        $this->sheetTypes = config()->array('files.sheets');
        $this->generatedTypes = [...$this->uploadTypes, ...config()->array('files.generated')];
    }

    /**
     * Stores an upload. Its type is sniffed from its bytes (never its name or the browser's claim) and must be on
     * the allow-list (config files.allowed); an image is re-encoded, which drops its metadata.
     *
     * @throws UploadRefused over files.max_upload_bytes, not an allowed type, or an image that cannot be read
     */
    public function putUpload(UploadedFile $file, string $module): StoredFile
    {
        [$bytes, $mime] = $this->checkedUpload($file, $this->uploadTypes);

        if (ImageReencoder::handles($mime)) {
            $bytes = $this->images->reencode($bytes, $mime);
        }

        return $this->store($bytes, $module, $mime, $file->getClientOriginalName(), Auth::id(), $this->uploadTypes);
    }

    /**
     * Stores an uploaded photo: as putUpload(), but only a type ImageReencoder takes (JPEG, PNG or WebP, as sniffed
     * from the bytes). Anything else, a PDF named photo.jpg among them, is refused (files.not_an_image) before any
     * object or `files` row is written. Always re-encoded.
     *
     * @throws UploadRefused over files.max_upload_bytes, not a picture, or a picture that cannot be read
     */
    public function putImage(UploadedFile $file, string $module): StoredFile
    {
        $imageTypes = array_filter($this->uploadTypes, fn (mixed $extension, int|string $mime): bool => ImageReencoder::handles((string) $mime), ARRAY_FILTER_USE_BOTH);
        [$bytes, $mime] = $this->checkedUpload($file, $imageTypes, 'files.not_an_image');

        return $this->store($this->images->reencode($bytes, $mime), $module, $mime, $file->getClientOriginalName(), Auth::id(), $imageTypes);
    }

    /**
     * Stores an uploaded spreadsheet (a bank statement, Banking F2): CSV text or an .xlsx workbook, as sniffed from its
     * bytes (config files.sheets), stored byte for byte. Kept apart from putUpload() so a photo field never takes a
     * spreadsheet. Its reader is the caller's to choose (sheetType()); the bytes are never run, only read as data.
     *
     * @throws UploadRefused over files.max_upload_bytes or not a sheet type
     */
    public function putSheet(UploadedFile $file, string $module): StoredFile
    {
        [$bytes, $mime] = $this->checkedUpload($file, $this->sheetTypes);

        return $this->store($bytes, $module, $mime, $file->getClientOriginalName(), Auth::id(), $this->sheetTypes);
    }

    /**
     * The type of an uploaded spreadsheet as putSheet() would sniff it from its bytes (CSV text or the .xlsx type,
     * XlsxBytes::MIME), without storing it: for a reader that reads the upload before it is stored (a preview).
     *
     * @throws UploadRefused over files.max_upload_bytes or not a sheet type
     */
    public function sheetType(UploadedFile $file): string
    {
        return $this->checkedUpload($file, $this->sheetTypes)[1];
    }

    /**
     * sheetType() and the SHA-256 of the bytes it read, in one read: what putSheet() will store them under, so a
     * caller can refuse the same file before storing it.
     *
     * @return array{mime: string, sha256: string}
     *
     * @throws UploadRefused over files.max_upload_bytes or not a sheet type
     */
    public function checkSheet(UploadedFile $file): array
    {
        [$bytes, $mime] = $this->checkedUpload($file, $this->sheetTypes);

        return ['mime' => $mime, 'sha256' => hash('sha256', $bytes)];
    }

    /**
     * The upload's bytes and its type sniffed from them, which must be one of $types.
     *
     * @param  array<array-key, mixed>  $types
     * @param  string  $refusal  the refusal of a type not in $types
     * @return array{string, string}
     */
    private function checkedUpload(UploadedFile $file, array $types, string $refusal = 'files.type_not_allowed'): array
    {
        // The bytes decide, not the size the upload reports: one byte past the limit is enough to refuse it.
        $max = max(0, config()->integer('files.max_upload_bytes'));
        $bytes = @file_get_contents($file->getRealPath() ?: $file->getPathname(), false, null, 0, $max + 1);
        if ($bytes === false) {
            throw new UploadRefused('files.unreadable');
        }
        if (strlen($bytes) > $max) {
            throw new UploadRefused('files.too_large');
        }

        $mime = $bytes === '' ? null : (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! is_string($mime) || ! isset($types[$mime])) {
            throw new UploadRefused($refusal);
        }

        return [$bytes, $mime];
    }

    /**
     * Stores a document the system made (a receipt PDF, a report export). $mime is the caller's, not sniffed, and
     * must be a type the store has an extension for (files.allowed or files.generated); nobody is recorded as its
     * uploader.
     */
    public function putGenerated(string $contents, string $module, string $mime, string $name): StoredFile
    {
        return $this->store($contents, $module, $mime, $name, null, $this->generatedTypes);
    }

    /** The file's bytes, as stored. */
    public function contents(StoredFile $file): string
    {
        return Storage::disk($file->disk)->get($file->path)
            ?? throw new RuntimeException("The stored file [{$file->id}] is missing from its disk.");
    }

    /**
     * A link that downloads the file for $minutes: the signed route platform.files.download in the current school.
     * Only a screen that has checked its own permission to see what the file belongs to mints one; the route then
     * checks the signature, the staff permission platform.files.download and that the file is the school's. With
     * $inline, a PDF or a picture is shown by the browser instead (live test M6); any other type still downloads.
     */
    public function temporaryUrl(StoredFile $file, int $minutes = 5, bool $inline = false): string
    {
        $school = $this->schoolOf($file);

        return URL::temporarySignedRoute('platform.files.download', now()->addMinutes($minutes), [
            'school' => $school->slug,
            'file' => $file->id,
            // Shown by the browser rather than saved (a PDF or a picture only; DownloadFile): part of the signature.
            ...($inline ? ['inline' => 1] : []),
        ]);
    }

    /**
     * A link the app opens for $minutes with no token and no session (plan F2, P10): the signed route
     * platform.files.app, which names the school by its id. The signature is the only authority there, so only an
     * endpoint that has checked its own permission to see what the file belongs to mints one. A PDF or a picture is
     * shown inline, anything else downloads.
     */
    public function appUrl(StoredFile $file, int $minutes = 5): string
    {
        $school = $this->schoolOf($file);

        return URL::temporarySignedRoute('platform.files.app', now()->addMinutes($minutes), [
            'tenant' => $school->id,
            'file' => $file->id,
        ]);
    }

    /** The current school, which must be $file's: a link is never minted for another school's file. */
    private function schoolOf(StoredFile $file): School
    {
        $school = $this->school->require();

        if ($file->school_id !== $school->id) {
            throw new LogicException("The file [{$file->id}] is not the current school's.");
        }

        return $school;
    }

    /**
     * @param  array<array-key, mixed>  $extensions  MIME => extension, the types this store may take
     */
    private function store(string $bytes, string $module, string $mime, string $name, int|string|null $userId, array $extensions): StoredFile
    {
        if (preg_match(self::MODULE, $module) !== 1) {
            throw new LogicException("[{$module}] is not a module key FileStore can store under.");
        }
        $extension = $extensions[$mime] ?? null;
        if (! is_string($extension)) {
            throw new LogicException("FileStore has no extension for [{$mime}] (config files.allowed, files.generated).");
        }

        $school = $this->school->require();
        $id = (string) Str::uuid7();
        $disk = config()->string('files.disk');
        $path = sprintf('schools/%s/%s/%s/%s.%s', $school->id, $module, $this->clock->today()->format('Y'), $id, $extension);

        if (! Storage::disk($disk)->put($path, $bytes)) {
            throw new RuntimeException("The file [{$path}] could not be stored.");
        }

        try {
            return StoredFile::query()->create([
                'id' => $id,
                'disk' => $disk,
                'path' => $path,
                'mime' => $mime,
                'size_bytes' => strlen($bytes),
                'sha256' => hash('sha256', $bytes),
                'original_name' => self::cleanName($name, $extension),
                'uploaded_by_user_id' => $userId === null ? null : (string) $userId,
                'retention' => FileRetention::Keep,
            ]);
        } catch (Throwable $e) {
            Storage::disk($disk)->delete($path);

            throw $e;
        }
    }

    /**
     * The name a file is stored and downloaded under: the given name's base, without path separators, control or
     * format characters (an RTL override can make `fdp.exe` read as `exe.pdf`), then the stored type's extension. The
     * uploader's own extension never survives, so a PDF uploaded as `slip.html` downloads as `slip.pdf`.
     */
    private static function cleanName(string $name, string $extension): string
    {
        $clean = (string) preg_replace('/[\p{Cc}\p{Cf}]/u', '', str_replace(['/', '\\'], '_', mb_scrub($name, 'UTF-8')));
        $dot = mb_strrpos($clean, '.');
        // No leading dot: a name like `.hidden` is a hidden file once someone saves it.
        $base = ltrim(trim(Str::limit($dot === false ? $clean : mb_substr($clean, 0, $dot), 200, '')), '.');

        return ($base === '' ? 'file' : $base).'.'.$extension;
    }
}
