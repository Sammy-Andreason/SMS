<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * The account a posting line goes to: through a mapping key the school points at an account (`fees.receivable`),
 * or an account's id (a fee head's income account, a deposit account). The Poster resolves a mapping when it posts.
 */
final readonly class AccountRef
{
    /** $value is the mapping key when $isMapping, the account's id otherwise. */
    private function __construct(
        public string $value,
        public bool $isMapping,
    ) {}

    public static function mapping(string $key): self
    {
        return new self($key, true);
    }

    /** Lower-cased: PostgreSQL reads a uuid in any case, so every id the Poster compares is in one. */
    public static function id(string $accountId): self
    {
        return new self(strtolower($accountId), false);
    }
}
