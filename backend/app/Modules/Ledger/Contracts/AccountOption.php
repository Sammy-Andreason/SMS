<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/** One account a picker may offer: its id, code and name. */
final readonly class AccountOption
{
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
    ) {}

    /** "code name", as LedgerAccount::label() shows an account. */
    public function label(): string
    {
        return $this->code.' '.$this->name;
    }
}
