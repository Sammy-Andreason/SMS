<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeePaymentFactory;
use App\Modules\Fees\PaymentMethod;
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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Money received (design 3.6): one amount by one method into one money account, with its bank journal number (or
 * cheque number), its receipt number, and its lines by student (D17). A voidable Fact (A4): once recorded only its
 * void columns and its stored receipt are set, each once (the freeze trigger); its journal (P6, `fees.payment`, its
 * id, `recorded`) is its record of the books, and `fees.payment.recorded` its audit event. Its id is the payment
 * form's (design 5.3), and `payload_hash` what was submitted under it, so a double submit returns it.
 *
 * @property string $id
 * @property string $school_id
 * @property string $receipt_no
 * @property string|null $receipt_file_id
 * @property CarbonImmutable $received_on the bank's date (D19), kept for the receipt and for matching
 * @property CarbonImmutable $entry_date the journal's date
 * @property PaymentMethod $method
 * @property string|null $deposit_account_id null only for an opening credit and a payment from the security deposit
 * @property string|null $bank_ref as typed
 * @property string|null $bank_ref_key as compared (Calculation\BankRefKey)
 * @property Money $amount
 * @property string|null $payer_name
 * @property string|null $note
 * @property string $recorded_by_user_id
 * @property CarbonImmutable $recorded_at
 * @property string $payload_hash
 * @property CarbonImmutable|null $voided_at
 * @property string|null $voided_by_user_id
 * @property string|null $void_reason
 * @property-read Collection<int, FeePaymentLine> $lines
 * @property-read User $recordedBy
 * @property-read User|null $voidedBy
 */
#[Fillable(['receipt_no', 'received_on', 'entry_date', 'method', 'deposit_account_id', 'bank_ref', 'bank_ref_key', 'amount', 'payer_name', 'note', 'recorded_by_user_id', 'recorded_at', 'payload_hash'])]
#[Classified(DataClass::Fact)]
#[UseFactory(FeePaymentFactory::class)]
class FeePayment extends Model
{
    /** @use HasFactory<FeePaymentFactory> */
    use BelongsToSchool, HasFactory, VoidColumns;

    protected $table = 'fee_payments';

    /** @return HasMany<FeePaymentLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(FeePaymentLine::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    /**
     * "Voided on 16 Nov 2026 by Karma Choden: The cheque bounced", in the school's time zone; null while it stands.
     * The receipt page and the VOID copy say it so.
     */
    /**
     * Whether it is an opening credit (C15: method opening, brought from the old books): numbered OPN-…, no money
     * these books received, so it has no receipt to print (review M3).
     */
    public function isOpeningCredit(): bool
    {
        return $this->method === PaymentMethod::Opening;
    }

    /**
     * Whether it came from the security deposit (pilot plan B2.4a, N5: method deposit, the fees part of a release,
     * numbered DEP-…): no money these books received, voided only by voiding its release (R20).
     */
    public function isFromDeposit(): bool
    {
        return $this->method === PaymentMethod::Deposit;
    }

    /**
     * Whether it has a receipt to print: only money these books received does (PaymentMethod::isReceived()); an
     * opening credit and a payment from the security deposit have none.
     */
    public function hasReceipt(): bool
    {
        return $this->method->isReceived();
    }

    protected function voidedNoteKey(): string
    {
        return 'fees.payment.voided_note';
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
            'received_on' => 'immutable_date',
            'entry_date' => 'immutable_date',
            'method' => PaymentMethod::class,
            'amount' => MoneyCast::class,
            'recorded_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
        ];
    }
}
