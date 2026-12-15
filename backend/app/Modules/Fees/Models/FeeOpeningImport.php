<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeeOpeningImportFactory;
use App\Modules\Fees\OpeningImportStatus;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Money\Money;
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
 * One upload of the student opening balances import (C15), written by StartOpeningImport, ConfirmOpeningImport and
 * the two import jobs, as the student import (Task 16). Draft: working state, not audited (the charges and credits
 * the commit makes are). rows (each student's admission number and balance) is encrypted and purged on commit or
 * failure; errors (row number => messages, 1 the header row) never quotes a cell.
 *
 * @property string $id
 * @property string $school_id
 * @property string $uploaded_by_user_id
 * @property OpeningImportStatus $status
 * @property list<array{row: int, fields: array<string, string>}>|null $rows the non-blank data rows, cells as text
 * @property array<int, list<string>> $errors
 * @property array<string, int> $summary students, arrears (how many), owed (chhetrum), credits (how many), credit (chhetrum), deposits (how many), deposit (chhetrum)
 * @property Carbon|null $committed_at
 * @property Carbon|null $expired_at when it was expired, not committed in time (Jobs\ExpireOpeningImports)
 * @property Carbon $created_at
 */
#[Fillable(['uploaded_by_user_id', 'status', 'rows', 'errors', 'summary', 'committed_at', 'expired_at'])]
#[Classified(DataClass::Draft)]
#[UseFactory(FeeOpeningImportFactory::class)]
class FeeOpeningImport extends Model
{
    /** @use HasFactory<FeeOpeningImportFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'fee_opening_imports';

    /** The columns' defaults, so a new model reads as the row will. */
    protected $attributes = ['errors' => '{}', 'summary' => '{}'];

    /** The private disk an upload waits on until its validation has read it. */
    public const string UPLOAD_DISK = 'local';

    public function uploadPath(): string
    {
        return self::uploadPathFor($this->school_id, $this->id);
    }

    /** Where an upload waits: imports/fees-opening/{school_id}/{import_id}.xlsx on UPLOAD_DISK. */
    public static function uploadPathFor(string $schoolId, string $importId): string
    {
        return "imports/fees-opening/{$schoolId}/{$importId}.xlsx";
    }

    /** Deletes the upload, if it is still there. */
    public static function discardUpload(string $schoolId, string $importId): void
    {
        Storage::disk(self::UPLOAD_DISK)->delete(self::uploadPathFor($schoolId, $importId));
    }

    /**
     * Fails it with $errors (row number => messages; 1 is the header row) and purges its rows, plus any $extra
     * attributes (expired_at): the one way an import becomes failed.
     *
     * @param  array<int, list<string>>  $errors
     * @param  array<string, mixed>  $extra
     */
    public function fail(array $errors, array $extra = []): void
    {
        $this->fill(['status' => OpeningImportStatus::Failed, 'rows' => null, 'errors' => $errors, ...$extra])->save();
    }

    /** Whether its upload is still on disk (its validation has not read it). */
    public function hasUpload(): bool
    {
        return Storage::disk(self::UPLOAD_DISK)->exists($this->uploadPath());
    }

    /** Whether it may be committed: validated, error-free, with students to save (read without the rows). */
    public function isReady(): bool
    {
        return $this->status === OpeningImportStatus::Validated && $this->errors === [] && $this->tally('students') > 0;
    }

    /** A count of its summary (students, arrears, credits, deposits). */
    public function tally(string $key): int
    {
        return $this->summary[$key] ?? 0;
    }

    /** A total of its summary (owed, credit, deposit). */
    public function total(string $key): Money
    {
        return Money::chhetrum($this->summary[$key] ?? 0);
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
            'status' => OpeningImportStatus::class,
            'rows' => 'encrypted:array',
            'errors' => 'array',
            'summary' => 'array',
            'committed_at' => 'datetime',
            'expired_at' => 'datetime',
        ];
    }
}
