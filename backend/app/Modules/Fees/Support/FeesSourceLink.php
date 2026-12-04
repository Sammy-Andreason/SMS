<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Posting\AdjustmentJournal;
use App\Modules\Fees\Posting\AdvanceApplied;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Posting\RefundPaid;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Contracts\SourceLink;
use Illuminate\Support\Str;

/**
 * Which Fees page shows a fee journal's source document (manifest `sourceLinks`, plan M1): a payment (and an opening
 * credit, posted as one) its receipt; a charge, an adjustment (a concession, a cancellation, a write-off), an
 * allocation (advance applied or released) and a refund the student's fees. Each is one read in the current school;
 * an id that is not one of its documents has no page.
 */
final readonly class FeesSourceLink implements SourceLink
{
    public function __construct(private CurrentSchool $current) {}

    public function url(string $sourceType, string $sourceId): ?string
    {
        if ($this->label($sourceType) === null || ! Str::isUuid($sourceId)) {
            return null;
        }
        $school = $this->current->require();

        if ($sourceType === PaymentRecorded::SOURCE_TYPE) {
            return FeePayment::query()->whereKey($sourceId)->exists()
                ? route('fees.payments.receipt', ['school' => $school, 'payment' => $sourceId])
                : null;
        }

        $student = $this->studentOf($sourceType, $sourceId);

        return $student === null ? null : route('fees.students.show', ['school' => $school, 'student' => $student]);
    }

    public function label(string $sourceType): ?string
    {
        return match ($sourceType) {
            PaymentRecorded::SOURCE_TYPE => (string) __('fees.source_link.payment'),
            ChargeIssued::SOURCE_TYPE, AdjustmentJournal::SOURCE_TYPE, AdvanceApplied::SOURCE_TYPE, RefundPaid::SOURCE_TYPE => (string) __('fees.source_link.student'),
            default => null,
        };
    }

    /** The student whose fees hold the document. */
    private function studentOf(string $sourceType, string $sourceId): ?string
    {
        $student = match ($sourceType) {
            ChargeIssued::SOURCE_TYPE => FeeCharge::query()->whereKey($sourceId)->value('student_id'),
            AdjustmentJournal::SOURCE_TYPE => FeeCharge::query()->whereIn('id', FeeChargeAdjustment::query()->whereKey($sourceId)->select('fee_charge_id'))->value('student_id'),
            AdvanceApplied::SOURCE_TYPE => FeeCharge::query()->whereIn('id', FeeAllocation::query()->whereKey($sourceId)->select('fee_charge_id'))->value('student_id'),
            RefundPaid::SOURCE_TYPE => FeeRefund::query()->whereKey($sourceId)->value('student_id'),
            default => null,
        };

        return is_string($student) ? $student : null;
    }
}
