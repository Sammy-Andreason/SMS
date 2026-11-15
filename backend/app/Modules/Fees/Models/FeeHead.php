<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeeHeadFactory;
use App\Modules\Fees\FeeAppliesTo;
use App\Modules\Fees\FeeBasis;
use App\Platform\Audit\Auditable;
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

/**
 * A fee head of the school (design 3.2): what a charge is for, how it is charged (basis), to whom (applies_to), and
 * the income and concession accounts its journals post to (ledger account ids, reached through
 * Ledger\Contracts\ChartAccounts; no relation, the ledger's models are its own). Archived, never deleted: an
 * archived head is not offered and not generated. Written by SaveFeeHead, ArchiveFeeHead and RestoreFeeHead.
 *
 * @property string $id
 * @property string $school_id
 * @property string $code
 * @property string $name
 * @property string|null $system_key
 * @property FeeBasis $basis
 * @property FeeAppliesTo $applies_to
 * @property string $income_account_id
 * @property string $concession_account_id
 * @property int $position
 * @property Carbon|null $archived_at
 */
#[Fillable(['code', 'name', 'system_key', 'basis', 'applies_to', 'income_account_id', 'concession_account_id', 'position', 'archived_at'])]
#[Classified(DataClass::Master)]
#[UseFactory(FeeHeadFactory::class)]
class FeeHead extends Model
{
    /** @use HasFactory<FeeHeadFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    /** The system key of the head opening balances are charged under (C15); the template seeds it, once. */
    public const string OPENING_BALANCE = 'opening_balance';

    protected $table = 'fee_heads';

    /**
     * Heads not archived: those offered and generated.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function live(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'basis' => FeeBasis::class,
            'applies_to' => FeeAppliesTo::class,
            'position' => 'integer',
            'archived_at' => 'datetime',
        ];
    }
}
