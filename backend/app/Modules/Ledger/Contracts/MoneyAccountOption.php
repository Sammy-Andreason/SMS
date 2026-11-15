<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/** A money account a picker may offer (where a payment is received, a refund paid from): id, code, name and kind. */
final readonly class MoneyAccountOption
{
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
        public MoneyKind $kind,
    ) {}
}
