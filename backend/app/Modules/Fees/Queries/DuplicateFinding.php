<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\DuplicateBankReference;

/**
 * What the duplicate check found for a number typed (DuplicateReference::lookup): the refusal the save would give
 * (the payment standing on that account with the key, neither a cheque), or none; and the warnings, which refuse
 * nothing, oldest first.
 */
final readonly class DuplicateFinding
{
    /** @param  list<DuplicateWarning>  $warnings */
    public function __construct(public ?DuplicateBankReference $refusal, public array $warnings) {}

    /** Nothing to show: no refusal and no warning. */
    public function isClear(): bool
    {
        return $this->refusal === null && $this->warnings === [];
    }
}
