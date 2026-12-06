<?php

declare(strict_types=1);

namespace App\Modules\Banking\Models;

use App\Modules\Banking\AdjustmentDirection;
use App\Modules\Banking\Database\Factories\BankAdjustmentFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Database\VoidColumns;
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
 * What a bank did on its own and its statement shows (design 3.10; plan F1): a charge it took (money out, P16) or
 * interest it paid (money in, P17), against a counter account (Bank charges or Bank interest earned by default). A
 * voidable Fact (A4), as a transfer, with its two dates (the bank's and the books'): RecordBankAdjustment records it with its journal (`banking.adjustment`, its id,
 * `recorded`), VoidBankAdjustment reverses it under `voided`. Its id is the form's (design 5.3).
 *
 * @property string $id
 * @property string $school_id
 * @property string $bank_ledger_account_id
 * @property CarbonImmutable $adjusted_on the day the bank's statement shows
 * @property CarbonImmutable $entry_date the day the books see it
 * @property AdjustmentDirection $direction
 * @property string $counter_account_id
 * @property Money $amount
 * @property string $description
 * @property string $recorded_by_user_id
 * @property CarbonImmutable $recorded_at
 * @property string $payload_hash
 * @property CarbonImmutable|null $voided_at
 * @property string|null $voided_by_user_id
 * @property string|null $void_reason
 * @property-read User $recordedBy
 * @property-read User|null $voidedBy
 */
#[Fillable(['bank_ledger_account_id', 'adjusted_on', 'entry_date', 'direction', 'counter_account_id', 'amount', 'description', 'recorded_by_user_id', 'recorded_at', 'payload_hash'])]
#[Classified(DataClass::Fact)]
#[UseFactory(BankAdjustmentFactory::class)]
class BankAdjustment extends Model
{
    /** @use HasFactory<BankAdjustmentFactory> */
    use BelongsToSchool, HasFactory, VoidColumns;

    protected $table = 'bank_adjustments';

    protected function voidedNoteKey(): string
    {
        return 'banking.voided_note';
    }

    /** @return BelongsTo<User, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by_user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'adjusted_on' => 'immutable_date',
            'entry_date' => 'immutable_date',
            'direction' => AdjustmentDirection::class,
            'amount' => MoneyCast::class,
            'recorded_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
        ];
    }
}
