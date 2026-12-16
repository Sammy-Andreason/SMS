<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\DuplicateBankReference;

/**
 * What the duplicate check found for a number typed (DuplicateReference::lookup): the refusal the save would give
 * (the payment standing on that account with the key, neither a cheque), or none; the warnings, which refuse
 * nothing, oldest first; and whether payment proof from a parent with the number waits in the queue ($claimWaiting,
 * Phase F review I2, P105), a warning too.
 */
final readonly class DuplicateFinding
{
    /** @param  list<DuplicateWarning>  $warnings */
    public function __construct(public ?DuplicateBankReference $refusal, public array $warnings, public bool $claimWaiting = false) {}

    /** Nothing to show: no refusal and no warning. */
    public function isClear(): bool
    {
        return $this->refusal === null && $this->warnings === [] && ! $this->claimWaiting;
    }

    /**
     * What the payment form shows under the field, refusing nothing: each warning's message, then the waiting proof's.
     *
     * @return list<string>
     */
    public function warningMessages(): array
    {
        $messages = array_map(fn (DuplicateWarning $warning): string => $warning->message(), $this->warnings);
        if ($this->claimWaiting) {
            $messages[] = (string) __('fees.payment.reference_warning.claim_waiting');
        }

        return $messages;
    }
}
