<?php

declare(strict_types=1);

namespace App\Modules\Fees\Http\Api\V1\Resources;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of a child's dues (ChildFees::dues), for the parent app. Amounts are ngultrum with two decimals (P6).
 *
 * @property array{charge_id: string, description: string, head: string, amount: Money, paid: Money, owed: Money, due_on: CarbonImmutable, status: 'paid'|'due'|'part_paid'|'overdue', discount: array{amount: Money, by: CarbonImmutable, text: string}|null} $resource
 */
final class DueResource extends JsonResource
{
    /** @var string|null */
    public static $wrap = null;

    /**
     * @return array{charge_id: string, description: string, head: string, amount: string, paid: string, owed: string, due_on: string, status: 'paid'|'due'|'part_paid'|'overdue', discount: array{amount: string, by: string, text: string}|null}
     */
    public function toArray(Request $request): array
    {
        $due = $this->resource;

        return [
            'charge_id' => $due['charge_id'],
            'description' => $due['description'],
            /** The fee head's name. */
            'head' => $due['head'],
            /** What was charged, less its cancellations in force. */
            'amount' => $due['amount']->formatPlain(),
            /** What is paid on it. */
            'paid' => $due['paid']->formatPlain(),
            /** What is still owed (concessions and write-offs are off it too). */
            'owed' => $due['owed']->formatPlain(),
            /** The due day (Y-m-d). */
            'due_on' => $due['due_on']->toDateString(),
            /** `overdue` once the due day and the school's grace days have passed with something owed. */
            'status' => $due['status'],
            /**
             * While a plan discount can still be earned on it (the charge is owed at full price until then): the
             * discount, the last day to pay by (Y-m-d) and the line to show ("Nu. 7,500.00 less if paid by 31 Mar
             * 2026"); else null.
             */
            'discount' => $due['discount'] === null ? null : [
                'amount' => $due['discount']['amount']->formatPlain(),
                'by' => $due['discount']['by']->toDateString(),
                'text' => $due['discount']['text'],
            ],
        ];
    }
}
