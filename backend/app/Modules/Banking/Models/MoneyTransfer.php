<?php

declare(strict_types=1);

namespace App\Modules\Banking\Models;

use App\Modules\Banking\Database\Factories\MoneyTransferFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Database\VoidColumns;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\VoidedNote;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money moved between two of the school's money accounts (design 3.10; plan F1): bank to bank, cash banked, a petty
 * cash top-up. A voidable Fact (A4): once recorded only its void columns are set, each once (the freeze trigger).
 * RecordTransfer records it with its journal (P15, `banking.transfer`, its id, `recorded`) and audits
 * `banking.transfer.recorded`; VoidTransfer reverses it under `voided`. Its id is the transfer form's (design 5.3), and
 * `payload_hash` what was submitted under it, so a double submit returns it.
 *
 * @property string $id
 * @property string $school_id
 * @property string $from_account_id the money account it left
 * @property string $to_account_id the money account it reached
 * @property CarbonImmutable $transferred_on the day the money moved
 * @property CarbonImmutable $entry_date the day the books see it
 * @property Money $amount
 * @property string|null $reference the bank's reference, as typed
 * @property string|null $reference_key the reference as the matcher reads it (ReferenceKey)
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
#[Fillable(['from_account_id', 'to_account_id', 'transferred_on', 'entry_date', 'amount', 'reference', 'reference_key', 'description', 'recorded_by_user_id', 'recorded_at', 'payload_hash'])]
#[Classified(DataClass::Fact)]
#[UseFactory(MoneyTransferFactory::class)]
class MoneyTransfer extends Model
{
    /** @use HasFactory<MoneyTransferFactory> */
    use BelongsToSchool, HasFactory, VoidColumns;

    protected $table = 'money_transfers';

    /** "Voided on 16 Nov 2026 by Karma Choden: Wrong account", in the school's time zone; null while it stands. */
    public function voidedNote(SchoolClock $clock): ?string
    {
        if ($this->voided_at === null) {
            return null;
        }
        $this->loadMissing('voidedBy');

        return (new VoidedNote($clock))->of($this->voided_at, $this->voidedBy?->display_name, $this->void_reason, 'banking.voided_note');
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
            'transferred_on' => 'immutable_date',
            'entry_date' => 'immutable_date',
            'amount' => MoneyCast::class,
            'recorded_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
        ];
    }
}
