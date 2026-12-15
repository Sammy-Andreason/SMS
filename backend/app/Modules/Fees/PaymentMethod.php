<?php

declare(strict_types=1);

namespace App\Modules\Fees;

use App\Modules\Ledger\Contracts\MoneyKind;

/**
 * How a payment came in (design 3.6, D18): an mBoB or MPay transfer, another bank transfer, a cheque or cash, each
 * into a money account; or `opening`, an opening credit brought from the old books (C15), into none. A bank journal
 * number, or a cheque's number, is required for all but cash (and an opening credit, which has none).
 */
enum PaymentMethod: string
{
    case Mbob = 'mbob';
    case Mpay = 'mpay';
    case BankTransfer = 'bank_transfer';
    case Cheque = 'cheque';
    case Cash = 'cash';
    case Opening = 'opening';

    /** Whether a payment by this method carries its bank journal number or cheque number (D18). */
    public function needsReference(): bool
    {
        return ! in_array($this, [self::Cash, self::Opening], true);
    }

    /**
     * The kind of money account a payment by this method is paid into (C7a fix round 1, review I2): a transfer or a
     * cheque into a bank account (its one P6 line is what a statement line matches, and the duplicate index is per
     * receiving bank account), cash into cash on hand; never petty cash, whose float is its own (design 3.9). An
     * opening credit is paid into none.
     */
    public function depositKind(): ?MoneyKind
    {
        return match ($this) {
            self::Mbob, self::Mpay, self::BankTransfer, self::Cheque => MoneyKind::Bank,
            self::Cash => MoneyKind::Cash,
            self::Opening => null,
        };
    }

    /** The methods a clerk records a payment by (RecordPayment): all but an opening credit, which is C15's. */
    public function isReceived(): bool
    {
        return $this !== self::Opening;
    }

    /**
     * The methods a security deposit may carry (pilot plan B2.2a, the `fee_deposits.method` CHECK): the ones a clerk
     * records a payment by, and `opening` for one brought from the old books. Named one by one, so a method added to
     * this enum later never widens the deposits' CHECK by itself.
     *
     * @return list<self>
     */
    public static function forDeposits(): array
    {
        return [self::Mbob, self::Mpay, self::BankTransfer, self::Cheque, self::Cash, self::Opening];
    }

    /**
     * The methods as a picker or filter offers them, labelled: every one, or ($receivedOnly) those a clerk records by.
     *
     * @return array<string, string> value => label
     */
    public static function options(bool $receivedOnly = false): array
    {
        $options = [];
        foreach (self::cases() as $method) {
            if (! $receivedOnly || $method->isReceived()) {
                $options[$method->value] = (string) __('fees.payment.method.'.$method->value);
            }
        }

        return $options;
    }
}
