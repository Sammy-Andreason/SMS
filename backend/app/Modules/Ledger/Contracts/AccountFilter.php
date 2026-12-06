<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

/**
 * Which live postable accounts a module may point a record at (phase E review I5): the one value ChartAccounts'
 * picker read, its check and its share lock take, so a new shape is a new value here, never a new pair of methods.
 * Every filter is over live postable accounts; archived accounts and groups are never in one.
 */
final readonly class AccountFilter
{
    private function __construct(
        public AccountFilterKind $kind,
        public ?AccountType $type = null,
    ) {}

    /** Any live postable account (a manual journal's line). */
    public static function any(): self
    {
        return new self(AccountFilterKind::Any);
    }

    /** A live postable account of $type (a fee head's income account, a supplier's default expense account). */
    public static function type(AccountType $type): self
    {
        return new self(AccountFilterKind::Type, $type);
    }

    /**
     * An account a supplier's bill or a petty cash voucher may be charged to (plan E2a, ruling 6): every expense
     * account, and an asset account that is neither a money account nor a control account (equipment bought on credit).
     * Never income, a liability, equity, the bank or a receivable.
     */
    public static function purchase(): self
    {
        return new self(AccountFilterKind::Purchase);
    }

    /**
     * The other side of a bank adjustment (Banking, F1): any type, but neither a money account nor a control account,
     * so an adjustment never moves money between money accounts nor touches a tied ledger.
     */
    public static function counter(): self
    {
        return new self(AccountFilterKind::Counter);
    }
}
