<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Jobs\ValidateStudentImport;
use App\Modules\People\Models\StudentImport;
use App\Modules\People\StudentImportStatus;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Http\UploadedFile;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;

/**
 * Starts a student import in the current school (Task 16): records it as validating, keeps the uploaded file at
 * imports/{school_id}/{import_id}.xlsx on the private local disk until ValidateStudentImport has read it (the job
 * deletes it), and queues that job. Refuses anything but an .xlsx of at most MAX_KB (FieldError file,
 * people.import.file_invalid). A Livewire upload's own temporary copy is deleted either way: it holds CIDs too.
 */
final readonly class StartStudentImport
{
    public const string DISK = 'local';

    /** The largest upload accepted, in kilobytes. */
    public const int MAX_KB = 5120;

    public function __construct(private CurrentSchool $current) {}

    public function handle(UploadedFile $file, string $uploadedByUserId): StudentImport
    {
        $this->current->require();

        try {
            if (mb_strtolower($file->getClientOriginalExtension()) !== 'xlsx' || $file->getSize() > self::MAX_KB * 1024) {
                throw new FieldError('file', 'people.import.file_invalid');
            }

            $import = StudentImport::query()->create([
                'uploaded_by_user_id' => $uploadedByUserId,
                'status' => StudentImportStatus::Validating,
            ]);

            $path = self::path($import);
            if ($file->storeAs(dirname($path), basename($path), self::DISK) === false) {
                throw new RuntimeException('The uploaded import file could not be stored.');
            }
        } finally {
            if ($file instanceof TemporaryUploadedFile) {
                $file->delete();
            }
        }

        ValidateStudentImport::dispatch($import->id);

        return $import;
    }

    /** Where the import's upload waits for validation, on DISK. */
    public static function path(StudentImport $import): string
    {
        return self::pathFor($import->school_id, $import->id);
    }

    /** The same path from the ids alone (a job whose import may be gone). */
    public static function pathFor(string $schoolId, string $importId): string
    {
        return "imports/{$schoolId}/{$importId}.xlsx";
    }
}
