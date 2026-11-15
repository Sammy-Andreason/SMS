<?php

declare(strict_types=1);

namespace App\Platform\Files;

use App\Platform\Files\Models\StoredFile;
use App\Platform\Tenancy\CurrentSchool;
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
 */
final readonly class FileStore
{
    /** A module key as it appears in the path. */
    private const string MODULE = '/^[a-z][a-z0-9_-]{0,39}$/';

    public function __construct(private CurrentSchool $school, private SchoolClock $clock, private ImageReencoder $images) {}

    /**
     * Stores an upload. Its type is sniffed from its bytes (never its name or the browser's claim) and must be on
     * the allow-list (config files.allowed); an image is re-encoded, which drops its metadata.
     *
     * @throws UploadRefused over files.max_upload_bytes, not an allowed type, or an image that cannot be read
     */
    public function putUpload(UploadedFile $file, string $module): StoredFile
    {
        $this->checkModule($module);

        $size = $file->getSize();
        if ($size === false || $size > $this->maxUploadBytes()) {
            throw new UploadRefused('files.too_large');
        }

        $bytes = @file_get_contents($file->getRealPath() ?: $file->getPathname());
        if ($bytes === false) {
            throw new UploadRefused('files.unreadable');
        }
        // The bytes themselves decide, not the size the upload reports.
        if (strlen($bytes) > $this->maxUploadBytes()) {
            throw new UploadRefused('files.too_large');
        }

        $mime = $bytes === '' ? null : (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! is_string($mime) || ! isset($this->allowed()[$mime])) {
            throw new UploadRefused('files.type_not_allowed');
        }

        if ($this->images->handles($mime)) {
            $bytes = $this->images->reencode($bytes, $mime);
        }

        return $this->store($bytes, $module, $mime, $file->getClientOriginalName(), Auth::id());
    }

    /**
     * Stores a document the system made (a receipt PDF). $mime is the caller's, not sniffed, and must be a type
     * the store has an extension for; nobody is recorded as its uploader.
     */
    public function putGenerated(string $contents, string $module, string $mime, string $name): StoredFile
    {
        $this->checkModule($module);

        if (! isset($this->allowed()[$mime])) {
            throw new LogicException("FileStore has no extension for [{$mime}] (config files.allowed).");
        }

        return $this->store($contents, $module, $mime, $name, null);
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
     * checks the signature, the staff permission platform.files.download and that the file is the school's.
     */
    public function temporaryUrl(StoredFile $file, int $minutes = 5): string
    {
        $school = $this->school->require();

        if ($file->school_id !== $school->id) {
            throw new LogicException("The file [{$file->id}] is not the current school's.");
        }

        return URL::temporarySignedRoute('platform.files.download', now()->addMinutes($minutes), [
            'school' => $school->slug,
            'file' => $file->id,
        ]);
    }

    private function store(string $bytes, string $module, string $mime, string $name, int|string|null $userId): StoredFile
    {
        $school = $this->school->require();
        $id = (string) Str::uuid7();
        $disk = config()->string('files.disk');
        $extension = $this->allowed()[$mime];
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
        $base = trim(Str::limit($dot === false ? $clean : mb_substr($clean, 0, $dot), 200, ''));

        return ($base === '' ? 'file' : $base).'.'.$extension;
    }

    private function checkModule(string $module): void
    {
        if (preg_match(self::MODULE, $module) !== 1) {
            throw new LogicException("[{$module}] is not a module key FileStore can store under.");
        }
    }

    private function maxUploadBytes(): int
    {
        return config()->integer('files.max_upload_bytes');
    }

    /** @return array<string, string> MIME => extension */
    private function allowed(): array
    {
        $allowed = [];
        foreach (config()->array('files.allowed') as $mime => $extension) {
            if (is_string($mime) && is_string($extension)) {
                $allowed[$mime] = $extension;
            }
        }

        return $allowed;
    }
}
