<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Database\Factories\FiscalPeriodFactory;
use App\Modules\Ledger\PeriodStatus;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One month of a financial year (design 3.12). Open, or closed by ClosePeriod and reopened by ReopenPeriod; its
 * close and reopen are audited as `ledger.period.closed` and `ledger.period.reopened`, and each writes a
 * ledger_period_events row. A posting holds the row FOR SHARE (B4) and a close takes it FOR UPDATE, so a posting
 * either commits before the close or is refused after it.
 *
 * @property string $id
 * @property string $school_id
 * @property string $fiscal_year_id
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property PeriodStatus $status
 * @property Carbon|null $closed_at
 * @property string|null $closed_by_user_id
 * @property-read FiscalYear $fiscalYear
 */
#[Fillable(['fiscal_year_id', 'starts_on', 'ends_on', 'status', 'closed_at', 'closed_by_user_id'])]
#[Classified(DataClass::Config)]
#[UseFactory(FiscalPeriodFactory::class)]
class FiscalPeriod extends Model
{
    /** @use HasFactory<FiscalPeriodFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $attributes = ['status' => 'open'];

    /**
     * @return BelongsTo<FiscalYear, $this>
     */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    /**
     * @return array<string, string>
     */
    protected function auditStatusVerbs(): array
    {
        return [PeriodStatus::Closed->value => 'closed', PeriodStatus::Open->value => 'reopened'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'status' => PeriodStatus::class,
            'closed_at' => 'datetime',
        ];
    }
}
