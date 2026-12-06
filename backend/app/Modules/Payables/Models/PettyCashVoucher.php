<?php

declare(strict_types=1);

namespace App\Modules\Payables\Models;

use App\Modules\Payables\Database\Factories\PettyCashVoucherFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Database\VoidColumns;
use App\Platform\Files\Models\StoredFile;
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
 * A petty cash voucher (design 3.9; plan E4): money spent from a petty cash float account on an account a bill may be
 * charged to, to a payee, with its receipt's photo, under its voucher number (PC-, D28). A voidable Fact (A4): once
 * recorded only its void columns are set, each once (the freeze trigger). RecordPettyCashVoucher records it with its
 * journal (P14, `payables.petty_cash_voucher`, its id, `recorded`) and audits `payables.petty_cash.recorded`;
 * VoidPettyCashVoucher reverses it under `voided`. Its id is the voucher form's (design 5.3), and `payload_hash` what was
 * submitted under it, so a double submit returns it.
 *
 * @property string $id
 * @property string $school_id
 * @property string $petty_cash_account_id the float it was spent from
 * @property string $voucher_no
 * @property CarbonImmutable $spent_on the day the money was spent
 * @property CarbonImmutable $entry_date the day the books see it
 * @property string $payee
 * @property string $description
 * @property string $expense_account_id
 * @property Money $amount
 * @property string|null $receipt_file_id
 * @property string $recorded_by_user_id
 * @property CarbonImmutable $recorded_at
 * @property string $payload_hash
 * @property CarbonImmutable|null $voided_at
 * @property string|null $voided_by_user_id
 * @property string|null $void_reason
 * @property-read StoredFile|null $receipt
 * @property-read User $recordedBy
 * @property-read User|null $voidedBy
 */
#[Fillable(['petty_cash_account_id', 'voucher_no', 'spent_on', 'entry_date', 'payee', 'description', 'expense_account_id', 'amount', 'receipt_file_id', 'recorded_by_user_id', 'recorded_at', 'payload_hash'])]
#[Classified(DataClass::Fact)]
#[UseFactory(PettyCashVoucherFactory::class)]
class PettyCashVoucher extends Model
{
    /** @use HasFactory<PettyCashVoucherFactory> */
    use BelongsToSchool, HasFactory, VoidColumns;

    protected $table = 'petty_cash_vouchers';

    /** "Voided on 16 Nov 2026 by Karma Choden: Bought twice", in the school's time zone; null while it stands. */
    public function voidedNote(SchoolClock $clock): ?string
    {
        if ($this->voided_at === null) {
            return null;
        }
        $this->loadMissing('voidedBy');

        return (new VoidedNote($clock))->of($this->voided_at, $this->voidedBy?->display_name, $this->void_reason, 'payables.petty_cash.voided_note');
    }

    /** @return BelongsTo<StoredFile, $this> */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'receipt_file_id');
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
            'spent_on' => 'immutable_date',
            'entry_date' => 'immutable_date',
            'amount' => MoneyCast::class,
            'recorded_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
        ];
    }
}
