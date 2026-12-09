<?php

declare(strict_types=1);

namespace App\Modules\Payables\Models;

use App\Modules\Payables\Database\Factories\CashCountFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A count of the cash in a petty cash or cash on hand account at the end of a day (design 3.15; plan E4, M6), with the
 * ledger's balance as of that day as it stood when the count was entered. An insert-only Fact: a recount is a new row,
 * and the latest of the day stands. RecordCashCount writes it; it posts nothing. The month close compares the count on
 * the month's last day with the balance worked out when it runs (Ledger\PayablesCloseChecks).
 *
 * @property string $id
 * @property string $school_id
 * @property string $money_account_id
 * @property CarbonImmutable $counted_on
 * @property Money $counted_amount
 * @property Money $ledger_amount the balance's size as of that day, when entered
 * @property bool $ledger_below_nothing whether that balance was negative
 * @property string|null $note
 * @property string $counted_by_user_id
 * @property CarbonImmutable $created_at
 * @property-read User $countedBy
 */
#[Fillable(['money_account_id', 'counted_on', 'counted_amount', 'ledger_amount', 'ledger_below_nothing', 'note', 'counted_by_user_id'])]
#[Classified(DataClass::Fact)]
#[UseFactory(CashCountFactory::class)]
class CashCount extends Model
{
    /** @use HasFactory<CashCountFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'cash_counts';

    /** @return BelongsTo<User, $this> */
    public function countedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counted_by_user_id');
    }

    /** What the books held for the float on the day counted, as they read when the count was entered (signed). */
    public function ledgerFigure(): Money
    {
        return $this->ledger_below_nothing ? Money::zero()->minusAllowingNegative($this->ledger_amount) : $this->ledger_amount;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'counted_on' => 'immutable_date',
            'counted_amount' => MoneyCast::class,
            'ledger_amount' => MoneyCast::class,
            'ledger_below_nothing' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }
}
