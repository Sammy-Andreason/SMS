<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\RefundMethod;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\MoneyAccountOption;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * The money accounts the fees screens offer, and the one rule the fee Actions check an account by (assertTakes()) (Ledger\Contracts\MoneyAccounts, which a screen may not reach itself): the
 * ones RecordPayment takes for a method (C7a ruling: a transfer or a cheque into a bank account, cash into cash on
 * hand, never petty cash; a refund the same, C10b), or every one (the payments list's filter and its column), by id, in code order.
 * Also the one question whether the school holds security deposits at all (heldAccountId(), isSetUp()).
 */
final readonly class DepositAccounts
{
    public function __construct(private MoneyAccounts $accounts, private ChartAccounts $chart) {}

    /** The account `fees.deposit` points at (security deposits held, pilot plan B2.2a), or null while the school has none. */
    public function heldAccountId(): ?string
    {
        return $this->chart->idForMapping(DepositReceived::HELD);
    }

    /** Whether the school has an account to hold deposits: the screens offer deposits only then. */
    public function isSetUp(): bool
    {
        return $this->heldAccountId() !== null;
    }

    /** @return array<string, string> account id => name; none for a method that is paid into no account */
    public function forMethod(?PaymentMethod $method): array
    {
        $kind = $method?->depositKind();

        return $kind === null ? [] : $this->names($kind);
    }

    /** @return array<string, string> account id => name: the ones MarkRefundPaid takes for a refund by $method (C10b, the same rule) */
    public function forRefund(RefundMethod $method): array
    {
        return $this->names($method->accountKind());
    }

    /**
     * The Actions' own check of an account they post to (RecordPayment, MarkRefundPaid; the C7a ruling, mirrored for
     * refunds): refused with $invalid unless it is a live money account of the school, asked first because an
     * archived or non-postable account would otherwise reach the lines trigger as a raw QueryException; then with
     * $wrongKind unless it is of $kind (any kind when null).
     */
    public function assertTakes(string $accountId, ?MoneyKind $kind, FieldError $invalid, FieldError $wrongKind): void
    {
        $this->accounts->assertTakes($accountId, $kind, $invalid, $wrongKind);
    }

    /**
     * The cash guard for money a fee Action pays out (a refund, a deposit refund; full test walk 2, Major 1), its lock:
     * the balance lock of $accountId when it is cash on hand (or a petty cash float), held until the transaction ends;
     * whether it is one. Taken before the month is locked, as every writer of a guarded balance takes it (Payables'
     * Concerns\LocksBills, step 5). A bank account takes no lock and is never checked.
     */
    public function lockCash(string $accountId): bool
    {
        return $this->accounts->lockCash($accountId);
    }

    /** What can leave $accountId on $paidOn (MoneyAccounts::canLeave()), read under lockCash() once the month is locked. */
    public function cashToGive(string $accountId, CarbonImmutable $paidOn): Money
    {
        return $this->accounts->canLeave($accountId, $paidOn);
    }

    /** @return array<string, string> account id => name */
    public function all(): array
    {
        return $this->names(null);
    }

    /** @return array<string, string> */
    private function names(?MoneyKind $kind): array
    {
        return MoneyAccountOption::labels($this->accounts->list($kind));
    }
}
