<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/** The party a control account's line carries: a student on Fees receivable, a supplier on Accounts payable. */
final readonly class PartyRef
{
    public function __construct(
        public PartyKind $kind,
        public string $id,
    ) {}
}
