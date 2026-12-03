<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeePaymentLineFactory;
use App\Modules\People\Models\Student;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * How much of a payment is for one student (design 3.6, D17). Insert-only (a Fact): never changed or removed, so it
 * is not Auditable; its payment's journal is its record. The lines of a payment add up to it (linesSumTo). What its
 * allocations in force do not take is the student's advance (D16; Queries\Outstanding::advancePerStudent).
 *
 * @property string $id
 * @property string $school_id
 * @property string $fee_payment_id
 * @property string $student_id
 * @property Money $amount
 * @property-read FeePayment $payment
 * @property-read Student $student
 * @property-read Collection<int, FeeAllocation> $allocations
 */
#[Fillable(['fee_payment_id', 'student_id', 'amount'])]
#[Classified(DataClass::Fact)]
#[UseFactory(FeePaymentLineFactory::class)]
class FeePaymentLine extends Model
{
    /** @use HasFactory<FeePaymentLineFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'fee_payment_lines';

    /** @return BelongsTo<FeePayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(FeePayment::class, 'fee_payment_id');
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return HasMany<FeeAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(FeeAllocation::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => MoneyCast::class];
    }
}
