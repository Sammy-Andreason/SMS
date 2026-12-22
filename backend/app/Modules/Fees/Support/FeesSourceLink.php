<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Posting\AdjustmentJournal;
use App\Modules\Fees\Posting\AdvanceApplied;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Posting\DepositKept;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Posting\RefundPaid;
use App\Platform\Ui\Contracts\SourceLink;
use App\Platform\Ui\LinkTarget;
use App\Platform\Ui\SourceIds;

/**
 * Which Fees page shows a fee journal's source document (manifest `sourceLinks`, plan M1): a payment (and an opening
 * credit, posted as one) its receipt; a charge, an adjustment (a concession, a cancellation, a write-off), an
 * allocation (advance applied or released), a refund, a security deposit (pilot plan B2.2a) and a release of one (B2.4b) the student's fees; a payment from the
 * deposit its page, as any payment's. A few reads per type in the current
 * school; an id that is not one of its documents has no page.
 */
final class FeesSourceLink implements SourceLink
{
    public function links(array $idsByType): array
    {
        $links = [];
        foreach ($idsByType as $type => $ids) {
            if ($type === PaymentRecorded::SOURCE_TYPE) {
                foreach (SourceIds::pluck(FeePayment::class, $ids) as $id => $payment) {
                    $links[$type][$id] = new LinkTarget('fees.payments.receipt', ['payment' => $payment], (string) __('fees.source_link.payment'));
                }

                continue;
            }
            $students = match ($type) {
                ChargeIssued::SOURCE_TYPE => SourceIds::pluck(FeeCharge::class, $ids, 'student_id'),
                AdjustmentJournal::SOURCE_TYPE => self::throughCharge(SourceIds::pluck(FeeChargeAdjustment::class, $ids, 'fee_charge_id')),
                AdvanceApplied::SOURCE_TYPE => self::throughCharge(SourceIds::pluck(FeeAllocation::class, $ids, 'fee_charge_id')),
                RefundPaid::SOURCE_TYPE => SourceIds::pluck(FeeRefund::class, $ids, 'student_id'),
                DepositReceived::SOURCE_TYPE => SourceIds::pluck(FeeDeposit::class, $ids, 'student_id'),
                DepositKept::SOURCE_TYPE => SourceIds::pluck(FeeDepositRelease::class, $ids, 'student_id'),
                default => [],
            };
            foreach ($students as $id => $student) {
                $links[$type][$id] = new LinkTarget('fees.students.show', ['student' => $student], (string) __('fees.source_link.student'));
            }
        }

        return $links;
    }

    /**
     * $charges (document id => its charge's id) as document id => the charge's student.
     *
     * @param  array<string, string>  $charges
     * @return array<string, string>
     */
    private static function throughCharge(array $charges): array
    {
        $students = SourceIds::pluck(FeeCharge::class, array_values(array_unique($charges)), 'student_id');

        return array_filter(array_map(fn (string $charge): ?string => $students[$charge] ?? null, $charges), is_string(...));
    }
}
