<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeeDepositFactory;
use App\Modules\Fees\DepositKind;
use App\Modules\Fees\PaymentMethod;
use App\Modules\People\Models\Student;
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
 * A student's security deposit (pilot plan B2.2a; spec 4.1, 4.2): money the school holds for the family, a liability
 * until it is given back or used, never income and never fees owed. A voidable Fact: once recorded only its void
 * columns are set, once (the freeze trigger); its journal (P24, `fees.deposit`, its id, `recorded`) is its record of
 * the books, and `fees.deposit.recorded` its audit event. Its id is the deposit form's (design 5.3), and
 * `payload_hash` what was submitted under it, so a double submit returns it.
 *
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property DepositKind $kind
 * @property Money $amount
 * @property CarbonImmutable $received_on the bank's date
 * @property CarbonImmutable $entry_date the journal's date
 * @property PaymentMethod $method
 * @property string|null $deposit_account_id null only for an opening deposit
 * @property string|null $bank_ref as typed
 * @property string|null $bank_ref_key as compared (Calculation\BankRefKey)
 * @property bool $same_transfer the accountant's "the same transfer" (R22): its number may be on a fee receipt or a sibling's deposit
 * @property string $receipt_no
 * @property string|null $payer_name
 * @property string|null $note
 * @property string $recorded_by_user_id
 * @property CarbonImmutable $recorded_at
 * @property string $payload_hash
 * @property CarbonImmutable|null $voided_at
 * @property string|null $voided_by_user_id
 * @property string|null $void_reason
 * @property-read Student $student
 * @property-read User $recordedBy
 * @property-read User|null $voidedBy
 */
#[Fillable(['student_id', 'kind', 'amount', 'received_on', 'entry_date', 'method', 'deposit_account_id', 'bank_ref', 'bank_ref_key', 'same_transfer', 'receipt_no', 'payer_name', 'note', 'recorded_by_user_id', 'recorded_at', 'payload_hash'])]
#[Classified(DataClass::Fact)]
#[UseFactory(FeeDepositFactory::class)]
class FeeDeposit extends Model
{
    /** @use HasFactory<FeeDepositFactory> */
    use BelongsToSchool, HasFactory, VoidColumns;

    protected $table = 'fee_deposits';

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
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

    protected function voidedNoteKey(): string
    {
        return 'fees.deposit.voided_note';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => DepositKind::class,
            'amount' => MoneyCast::class,
            'received_on' => 'immutable_date',
            'entry_date' => 'immutable_date',
            'method' => PaymentMethod::class,
            'same_transfer' => 'boolean',
            'recorded_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
        ];
    }
}
