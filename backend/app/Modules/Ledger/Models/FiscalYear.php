<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\Database\Factories\FiscalYearFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A financial year of the school's books (design 3.11): twelve months from a first of the month, made with its
 * periods by CreateFiscalYear. Named `2027`, or `2027-28` when it crosses calendar years.
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 */
#[Fillable(['name', 'starts_on', 'ends_on'])]
#[Classified(DataClass::Config)]
#[UseFactory(FiscalYearFactory::class)]
class FiscalYear extends Model
{
    /** @use HasFactory<FiscalYearFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    /**
     * @return HasMany<FiscalPeriod, $this>
     */
    public function periods(): HasMany
    {
        return $this->hasMany(FiscalPeriod::class);
    }

    /**
     * The year's budget in force: approved, and not replaced by a revision (the one BudgetReads::approved() reads), for
     * a list to load with its rows.
     *
     * @return HasOne<Budget, $this>
     */
    public function inForceBudget(): HasOne
    {
        return $this->hasOne(Budget::class)->where('status', BudgetStatus::Approved)->whereNull('superseded_at');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['starts_on' => 'immutable_date', 'ends_on' => 'immutable_date'];
    }
}
