<?php

declare(strict_types=1);

namespace App\Modules\Fees\Import;

use RuntimeException;

/** A row of the opening balances import refused at its commit: the sheet's row number and the message for it. */
final class OpeningRowRefused extends RuntimeException
{
    public function __construct(public readonly int $row, public readonly string $reason)
    {
        parent::__construct('An opening balances row was refused.');
    }
}
