<?php

declare(strict_types=1);

namespace App\Modules\Fees\Http\Api\V1\Resources;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A child's fees for the parent app: the figures (ChildFees::summary) and the dues, not wrapped in `data`.
 *
 * @property array{summary: array{owed: Money, overdue: Money, paid: Money, advance: Money}, dues: list<array{charge_id: string, description: string, head: string, amount: Money, paid: Money, owed: Money, due_on: CarbonImmutable, status: 'paid'|'due'|'part_paid'|'overdue', discount: array{amount: Money, by: CarbonImmutable, text: string}|null}>} $resource
 */
final class ChildFeesResource extends JsonResource
{
    /** @var string|null */
    public static $wrap = null;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $summary = $this->resource['summary'];

        return [
            'summary' => [
                /** What is owed over the dues shown. */
                'owed' => $summary['owed']->formatPlain(),
                /** What of it is overdue. */
                'overdue' => $summary['overdue']->formatPlain(),
                /** What is paid on the dues shown. */
                'paid' => $summary['paid']->formatPlain(),
                /** What the child holds in advance and may still use. */
                'advance' => $summary['advance']->formatPlain(),
            ],
            /** This academic year's charges and any earlier one still owed, by due day. */
            'dues' => DueResource::collection($this->resource['dues']),
        ];
    }
}
