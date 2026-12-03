<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Jobs\ValidateOpeningImport;
use App\Modules\Fees\Models\FeeOpeningImport;
use App\Modules\Fees\OpeningImportStatus;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Http\UploadedFile;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;
use Throwable;

/**
 * Starts an opening balances import (C15, as StartStudentImport, Task 16): records it as validating, uploaded by the
 * signed-in user (fees.setup.manage), keeps the file at FeeOpeningImport::uploadPath() until ValidateOpeningImport has
 * read it (the job deletes it), and queues that job after the commit. Refuses anything but an .xlsx of at most MAX_KB
 * (`file`, `fees.opening.import.file_invalid`). A Livewire upload's own temporary copy is deleted either way.
 */
final readonly class StartOpeningImport
{
    /** The largest upload accepted, in kilobytes. */
    public const int MAX_KB = 2048;

    public function __construct(private CurrentSchool $current) {}

    public function handle(UploadedFile $file): FeeOpeningImport
    {
        try {
            $this->current->require();
            $userId = AccessContext::require(FeesPermission::SETUP)->userId;
            if (mb_strtolower($file->getClientOriginalExtension()) !== 'xlsx' || $file->getSize() > self::MAX_KB * 1024) {
                throw new FieldError('file', 'fees.opening.import.file_invalid');
            }

            $stored = null;

            try {
                return Transactions::run(function () use ($file, $userId, &$stored): FeeOpeningImport {
                    $import = FeeOpeningImport::query()->create(['uploaded_by_user_id' => $userId, 'status' => OpeningImportStatus::Validating]);
                    $path = $import->uploadPath();
                    if ($file->storeAs(dirname($path), basename($path), FeeOpeningImport::UPLOAD_DISK) === false) {
                        throw new RuntimeException('The uploaded opening balances file could not be stored.');
                    }
                    $stored = $import;
                    ValidateOpeningImport::dispatch($import->id);

                    return $import;
                });
            } catch (Throwable $e) {
                // Rolled back after the file was stored: no import row will ever point at it.
                if ($stored instanceof FeeOpeningImport) {
                    FeeOpeningImport::discardUpload($stored->school_id, $stored->id);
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
