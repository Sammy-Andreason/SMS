<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\Models\FeePayment;
use Carbon\CarbonImmutable;

/**
 * The receipts voided over a range (design 8.1, C14), by the day the books date the void (FeeCollections::voidDays:
 * the reversal journal's day; carry 2), each with who voided it and why.
 */
final class VoidedReceipts
{
    /**
     * In the order of the void's day, then the receipt number.
     *
     * @return list<array{payment: FeePayment, voidedOn: CarbonImmutable}>
     */
    public static function between(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = FeeCollections::voidDays($from, $to);
        if ($days === []) {
            return [];
        }

        $voided = [];
        foreach (FeePayment::query()->whereIn('id', array_keys($days))->with('voidedBy:id,display_name')->get() as $payment) {
            $voided[] = ['payment' => $payment, 'voidedOn' => $days[$payment->id]];
        }
        usort($voided, fn (array $a, array $b): int => [$a['voidedOn']->toDateString(), $a['payment']->receipt_no] <=> [$b['voidedOn']->toDateString(), $b['payment']->receipt_no]);

        return $voided;
    }
}
