<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

use App\Platform\Money\Money;
use InvalidArgumentException;

/**
 * One line of a posting: an account, a side and a positive amount, with the party a control account needs. A line
 * of nothing or less is a recipe's mistake, refused here (the sign lives in the side).
 */
final readonly class PostingLine
{
    public function __construct(
        public AccountRef $account,
        public Side $side,
        public Money $amount,
        public ?PartyRef $party = null,
        public ?string $memo = null,
    ) {
        if (! $amount->isPositive()) {
            throw new InvalidArgumentException('A posting line carries a positive amount; its side says which way it goes.');
        }
    }
}
