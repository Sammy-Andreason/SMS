<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions\Input;

use App\Platform\Money\Money;

/**
 * One student's part of a payment (D17): how much, and, when the clerk changed the allocation on the form, the split
 * typed (each charge and its amount; the Allocator only checks it). Without one, the default order settles it (D15).
 */
final readonly class PaymentLineInput
{
    /**
     * @param  list<array{chargeId: string, amount: Money}>|null  $manualSplit
     */
    public function __construct(
        public string $studentId,
        public Money $amount,
        public ?array $manualSplit = null,
    ) {}
}
