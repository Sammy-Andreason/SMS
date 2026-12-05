<?php

declare(strict_types=1);

namespace App\Modules\Payables\Models;

use App\Modules\Payables\Database\Factories\BillPaymentFactory;
use App\Modules\Payables\PayMethod;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A payment to a supplier (design 3.9; plan E3): one amount by one method from one money account, with what was
 * deducted at source (D39), its payment voucher number (D28) and its allocations to the supplier's bills, which add up
 * to the amount and the tax deducted. A voidable Fact (A4): once recorded only its void columns and its stored voucher
 * are set, each once (the freeze trigger). PayBills records it with its journal (P13, `payables.bill_payment`, its id,
 * `recorded`) and audits `payables.bill_payment.recorded`; VoidBillPayment reverses it under `voided`. Its id is the pay
 * form's (design 5.3), and `payload_hash` what was submitted under it, so a double submit returns it.
 *
 * @property string $id
 * @property string $school_id
 * @property string $supplier_id
 * @property string $voucher_no
 * @property string|null $voucher_file_id its stored voucher PDF, once rendered
 * @property CarbonImmutable $paid_on the day the money left
 * @property CarbonImmutable $entry_date the day the books see it
 * @property PayMethod $method
 * @property string $paid_from_account_id the money account it left
 * @property string|null $reference the transfer or cheque number, as typed
 * @property string|null $reference_key the reference normalised (Platform\Support\ReferenceKey)
 * @property Money $amount what left the money account
 * @property Money $withheld_amount what was deducted at source (D39)
 * @property string $recorded_by_user_id
 * @property CarbonImmutable $recorded_at
 * @property string $payload_hash
 * @property CarbonImmutable|null $voided_at
 * @property string|null $voided_by_user_id
 * @property string|null $void_reason
 * @property-read Supplier $supplier
 * @property-read Collection<int, BillPaymentAllocation> $allocations
 * @property-read User $recordedBy
 * @property-read User|null $voidedBy
 * @property-read StoredFile|null $voucher
 */
#[Fillable(['supplier_id', 'voucher_no', 'paid_on', 'entry_date', 'method', 'paid_from_account_id', 'reference', 'reference_key', 'amount', 'withheld_amount', 'recorded_by_user_id', 'recorded_at', 'payload_hash'])]
#[Classified(DataClass::Fact)]
#[UseFactory(BillPaymentFactory::class)]
class BillPayment extends Model
{
    /** @use HasFactory<BillPaymentFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'bill_payments';

    /** What it settles of the supplier's bills: its amount and the tax deducted (design 3.9). */
    public function settled(): Money
    {
        return $this->amount->plus($this->withheld_amount);
    }

    /**
     * Payments that stand (not voided): the ones whose allocations count against their bills (BillReads::paidOn(),
     * BillTriggers::withinBill).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function standing(Builder $query): void
    {
        $query->whereNull('bill_payments.voided_at');
    }

    /**
     * "Voided on 16 Nov 2026 by Karma Choden: The cheque bounced", in the school's time zone; null while it stands.
     */
    public function voidedNote(SchoolClock $clock): ?string
    {
        $voidedAt = $this->voided_at;
        if ($voidedAt === null) {
            return null;
        }
        $this->loadMissing('voidedBy');

        return (string) __('payables.payment.voided_note', [
            'date' => $clock->local($voidedAt)->translatedFormat(Column::DATE_FORMAT),
            'name' => $this->voidedBy->display_name ?? '',
            'reason' => (string) $this->void_reason,
        ]);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return HasMany<BillPaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(BillPaymentAllocation::class);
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

    /** @return BelongsTo<StoredFile, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'voucher_file_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'paid_on' => 'immutable_date',
            'entry_date' => 'immutable_date',
            'method' => PayMethod::class,
            'amount' => MoneyCast::class,
            'withheld_amount' => MoneyCast::class,
            'recorded_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
        ];
    }
}
