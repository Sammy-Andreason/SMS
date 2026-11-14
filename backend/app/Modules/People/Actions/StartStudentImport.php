<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Jobs\ValidateStudentImport;
use App\Modules\People\Models\StudentImport;
use App\Modules\People\StudentImportStatus;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;
use Throwable;

/**
 * Starts a student import in the current school (Task 16): records it as validating, keeps the uploaded file at
 * StudentImport::uploadPath() until ValidateStudentImport has read it (the job deletes it), and queues that job. Refuses anything but an .xlsx of at most MAX_KB (FieldError file,
 * people.import.file_invalid). A Livewire upload's own temporary copy is deleted either way: it holds CIDs too.
 */
final readonly class StartStudentImport
{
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

            // One transaction: a file that cannot be stored leaves no import behind, and the job is queued after
            // the commit (SchoolJob), so it never runs before the row exists.
            $stored = null;

            try {
                return DB::transaction(function () use ($file, $uploadedByUserId, &$stored): StudentImport {
                    $import = StudentImport::query()->create([
                        'uploaded_by_user_id' => $uploadedByUserId,
                        'status' => StudentImportStatus::Validating,
                    ]);

                    $path = $import->uploadPath();
                    if ($file->storeAs(dirname($path), basename($path), StudentImport::UPLOAD_DISK) === false) {
                        throw new RuntimeException('The uploaded import file could not be stored.');
                    }
                    $stored = $import;

                    ValidateStudentImport::dispatch($import->id);

                    return $import;
                });
            } catch (Throwable $e) {
                // Rolled back after the file was stored: no import row will ever point at it (nor will expiry find
                // it), and it holds CIDs.
                if ($stored instanceof StudentImport) {
                    StudentImport::discardUpload($stored->school_id, $stored->id);
                }

                throw $e;
            }
        } finally {
            if ($file instanceof TemporaryUploadedFile) {
                $file->delete();
            }
        }
    }
}
