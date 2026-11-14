<?php

declare(strict_types=1);

namespace App\Modules\People\Actions;

use App\Modules\People\Jobs\CommitStudentImport;
use App\Modules\People\Models\StudentImport;
use App\Modules\People\StudentImportStatus;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\DB;

/**
 * The "Import N students" button (Task 16): under a lock on the import, refuses unless it is validated with no
 * errors (FieldError import, people.import.not_ready), then marks it committing and queues CommitStudentImport,
 * once. A second confirm (another tab, a double click) finds it committing and is refused.
 */
final readonly class ConfirmStudentImport
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(StudentImport $import): void
    {
        $this->current->require();

        DB::transaction(function () use ($import): void {
            $locked = StudentImport::query()->whereKey($import->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->isReady()) {
                throw new FieldError('import', 'people.import.not_ready');
            }

            $locked->fill(['status' => StudentImportStatus::Committing])->save();
            CommitStudentImport::dispatch($locked->id);
        });
    }
}
