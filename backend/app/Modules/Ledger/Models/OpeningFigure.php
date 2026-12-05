<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Database\Factories\OpeningFigureFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One account's balance in the old books' closing trial balance, as the accountant typed it (design 3.16; plan L4,
 * M11): on one side, never nothing. Written only by SaveOpeningFigures; audited as `ledger.opening_figure.*`.
 *
 * @property string $id
 * @property string $school_id
 * @property string $account_id
 * @property Money $debit_amount
 * @property Money $credit_amount
 * @property-read LedgerAccount $account
 */
#[Fillable(['account_id', 'debit_amount', 'credit_amount'])]
#[Classified(DataClass::Config)]
#[UseFactory(OpeningFigureFactory::class)]
class OpeningFigure extends Model
{
    /** @use HasFactory<OpeningFigureFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'ledger_opening_figures';

    /** @return BelongsTo<LedgerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['debit_amount' => MoneyCast::class, 'credit_amount' => MoneyCast::class];
    }
}
