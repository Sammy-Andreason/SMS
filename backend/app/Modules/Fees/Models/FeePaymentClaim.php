<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\Database\Factories\FeePaymentClaimFactory;
use App\Modules\Fees\PaymentMethod;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Files\Models\StoredFile;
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
 * A parent's proof of a fee payment, sent from the app (F4; table `fee_payment_claims`): SendPaymentClaim writes it
 * waiting, and accounts confirm it as a payment or reject it (F5). Once checked it never changes (the freeze trigger).
 * Its id is the phone's. Auditable writes `fees.claim.created`, `.confirmed` and `.rejected`.
 *
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property string $sent_by_guardian_id
 * @property Money $amount
 * @property PaymentMethod $method mbob or mpay
 * @property string $journal_number as typed, trimmed
 * @property string $journal_key as compared (Calculation\BankRefKey)
 * @property CarbonImmutable $paid_on
 * @property string $screenshot_file_id
 * @property string|null $note
 * @property ClaimStatus $status
 * @property CarbonImmutable $sent_at
 * @property string|null $checked_by_user_id
 * @property CarbonImmutable|null $checked_at
 * @property string|null $fee_payment_id the payment it was confirmed as
 * @property string|null $reject_reason
 * @property string|null $recorded_payment_id on a claim rejected because its number already stood on this payment for
 *                                            its child (RejectPaymentClaim; P123)
 * @property-read Student $student
 * @property-read Guardian $sentBy
 * @property-read StoredFile $screenshot
 * @property-read FeePayment|null $payment
 * @property-read FeePayment|null $recordedPayment
 */
#[Fillable(['student_id', 'sent_by_guardian_id', 'amount', 'method', 'journal_number', 'journal_key', 'paid_on', 'screenshot_file_id', 'note', 'status', 'sent_at'])]
#[Classified(DataClass::Master)]
#[UseFactory(FeePaymentClaimFactory::class)]
class FeePaymentClaim extends Model
{
    /** @use HasFactory<FeePaymentClaimFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    /** The stable key a notice about a claim names, and the morph alias. */
    public const string TARGET_KIND = 'fees.claim';

    protected $table = 'fee_payment_claims';

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return BelongsTo<Guardian, $this> */
    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(Guardian::class, 'sent_by_guardian_id');
    }

    /** @return BelongsTo<StoredFile, $this> */
    public function screenshot(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'screenshot_file_id');
    }

    /** @return BelongsTo<FeePayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(FeePayment::class, 'fee_payment_id');
    }

    /** @return BelongsTo<FeePayment, $this> */
    public function recordedPayment(): BelongsTo
    {
        return $this->belongsTo(FeePayment::class, 'recorded_payment_id');
    }

    /**
     * The payment this claim was found already recorded as, while it stands (P123, P125): a rejected claim's
     * recorded payment, not voided. Null otherwise, and once that payment is voided (the claim reads as a plain
     * rejection). The app's status and the accounts screen read it alike (owner decision D5a).
     */
    public function alreadyRecordedAs(): ?FeePayment
    {
        $recorded = $this->status === ClaimStatus::Rejected ? $this->recordedPayment : null;

        return $recorded?->voided_at === null ? $recorded : null;
    }

    /** @return array<string, string> */
    protected function auditStatusVerbs(): array
    {
        return [
            ClaimStatus::Confirmed->value => 'confirmed',
            ClaimStatus::Rejected->value => 'rejected',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class,
            'method' => PaymentMethod::class,
            'paid_on' => 'immutable_date',
            'status' => ClaimStatus::class,
            'sent_at' => 'immutable_datetime',
            'checked_at' => 'immutable_datetime',
        ];
    }
}
