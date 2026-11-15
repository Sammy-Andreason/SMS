<?php

declare(strict_types=1);

namespace App\Platform\Reporting\Models;

use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportStatus;
use App\Platform\Tenancy\BelongsToSchool;
use Database\Factories\ReportRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One queued export (table `report_runs`): created by ExportReport, run by RunReportJob through RunReport, and
 * otherwise frozen. Its file is the export, stored in `files`.
 *
 * @property string $id
 * @property string $school_id
 * @property string $report_key
 * @property array<string, mixed> $params
 * @property ReportFormat $format
 * @property ReportStatus $status
 * @property string|null $file_id
 * @property string $requested_by_user_id
 * @property Carbon|null $finished_at
 * @property string|null $error the class of the error a failed run raised, never its message
 * @property Carbon $created_at
 */
#[Fillable(['report_key', 'params', 'format', 'status', 'requested_by_user_id'])]
#[Classified(DataClass::Fact)]
#[UseFactory(ReportRunFactory::class)]
class ReportRun extends Model
{
    /** @use HasFactory<ReportRunFactory> */
    use BelongsToSchool, HasFactory;

    /** @return BelongsTo<StoredFile, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'file_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'params' => 'array',
            'format' => ReportFormat::class,
            'status' => ReportStatus::class,
            'finished_at' => 'datetime',
        ];
    }
}
