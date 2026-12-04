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
use App\Platform\Ui\Contracts\SourceLink;
use App\Platform\Ui\LinkTarget;
use Illuminate\Support\Str;

/**
 * Which Fees page shows a fee journal's source document (manifest `sourceLinks`, plan M1): a payment (and an opening
 * credit, posted as one) its receipt; a charge, an adjustment (a concession, a cancellation, a write-off), an
 * allocation (advance applied or released) and a refund the student's fees. Each is one read in the current school;
 * an id that is not one of its documents has no page.
 */
final class FeesSourceLink implements SourceLink
{
    public function link(string $sourceType, string $sourceId): ?LinkTarget
    {
        if (! Str::isUuid($sourceId)) {
            return null;
        }

        if ($sourceType === PaymentRecorded::SOURCE_TYPE) {
            return FeePayment::query()->whereKey($sourceId)->exists()
                ? new LinkTarget('fees.payments.receipt', ['payment' => $sourceId], (string) __('fees.source_link.payment'))
                : null;
        }

        $student = match ($sourceType) {
            ChargeIssued::SOURCE_TYPE => FeeCharge::query()->whereKey($sourceId)->value('student_id'),
            AdjustmentJournal::SOURCE_TYPE => FeeCharge::query()->whereIn('id', FeeChargeAdjustment::query()->whereKey($sourceId)->select('fee_charge_id'))->value('student_id'),
            AdvanceApplied::SOURCE_TYPE => FeeCharge::query()->whereIn('id', FeeAllocation::query()->whereKey($sourceId)->select('fee_charge_id'))->value('student_id'),
            RefundPaid::SOURCE_TYPE => FeeRefund::query()->whereKey($sourceId)->value('student_id'),
            default => null,
        };

        return is_string($student) ? new LinkTarget('fees.students.show', ['student' => $student], (string) __('fees.source_link.student')) : null;
    }
}
