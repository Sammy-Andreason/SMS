<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\StudentImportFactory;
use App\Modules\People\StudentImportStatus;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * One upload of the student import (Task 16), written by StartStudentImport, ConfirmStudentImport and the two
 * import jobs. Draft: working state, not audited (what the commit creates is). rows holds CIDs: encrypted, and
 * purged on commit; errors never holds one.
 *
 * @property string $id
 * @property string $school_id
 * @property string $uploaded_by_user_id
 * @property StudentImportStatus $status
 * @property list<array{row: int, fields: array<string, string>}>|null $rows the non-blank data rows, cells as text
 * @property array<int, list<string>> $errors row number (1 is the header row) => messages
 * @property array<string, int|string|null> $summary students, guardians_new, guardians_reused, and the academic_year_id validated against
 * @property Carbon|null $committed_at
 * @property Carbon|null $expired_at when it was expired, not committed in time (ExpireStudentImports)
 * @property Carbon $created_at
 */
#[Fillable(['uploaded_by_user_id', 'status', 'rows', 'errors', 'summary', 'committed_at', 'expired_at'])]
#[Classified(DataClass::Draft)]
#[UseFactory(StudentImportFactory::class)]
class StudentImport extends Model
{
    /** @use HasFactory<StudentImportFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'student_imports';

    /** The columns' defaults, so a new model reads as the row will. */
    protected $attributes = ['errors' => '{}', 'summary' => '{}'];

    /** The private disk an upload waits on until its validation has read it. */
    public const string UPLOAD_DISK = 'local';

    /** Where this import's upload waits: imports/{school_id}/{import_id}.xlsx on UPLOAD_DISK. */
    public function uploadPath(): string
    {
        return self::uploadPathFor($this->school_id, $this->id);
    }

    /** The same path from the ids alone (a job whose import may be gone). */
    public static function uploadPathFor(string $schoolId, string $importId): string
    {
        return "imports/{$schoolId}/{$importId}.xlsx";
    }

    /** Deletes the upload, if it is still there (it holds CIDs). */
    public static function discardUpload(string $schoolId, string $importId): void
    {
        Storage::disk(self::UPLOAD_DISK)->delete(self::uploadPathFor($schoolId, $importId));
    }

    /**
     * Fails it with $errors (row number => messages; 1 is the header row) and purges its rows, plus any $extra
     * attributes (expired_at). The one way an import becomes failed.
     *
     * @param  array<int, list<string>>  $errors
     * @param  array<string, mixed>  $extra
     */
    public function fail(array $errors, array $extra = []): void
    {
        $this->fill(['status' => StudentImportStatus::Failed, 'rows' => null, 'errors' => $errors, ...$extra])->save();
    }

    /**
     * Whether it may be confirmed: validated, error-free, with rows to save. Read from the status and the summary,
     * never the rows (a validated import holds its rows until it fails, expires or is committed), so a screen need
     * not decrypt them.
     */
    public function isReady(): bool
    {
        return $this->status === StudentImportStatus::Validated && $this->errors === [] && $this->studentCount() > 0;
    }

    /** How many students the file holds (its summary). */
    public function studentCount(): int
    {
        $students = $this->summary['students'] ?? 0;

        return is_int($students) ? $students : 0;
    }

    public function isFailed(): bool
    {
        return $this->status === StudentImportStatus::Failed;
    }

    public function isCommitted(): bool
    {
        return $this->status === StudentImportStatus::Committed;
    }

    /**
     * Everything but the encrypted rows, for a screen.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withoutRows(Builder $query): void
    {
        $query->select(['id', 'school_id', 'uploaded_by_user_id', 'status', 'errors', 'summary', 'committed_at', 'expired_at', 'created_at', 'updated_at']);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => StudentImportStatus::class,
            'rows' => 'encrypted:array',
            'errors' => 'array',
            'summary' => 'array',
            'committed_at' => 'datetime',
            'expired_at' => 'datetime',
        ];
    }
}
