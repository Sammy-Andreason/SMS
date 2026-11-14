<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\StudentImportFactory;
use App\Modules\People\StudentImportStatus;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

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

    /** Whether it may be confirmed: validated, error-free, its rows still held. */
    public function isReady(): bool
    {
        return $this->status === StudentImportStatus::Validated && $this->errors === [] && $this->rows !== null;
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
