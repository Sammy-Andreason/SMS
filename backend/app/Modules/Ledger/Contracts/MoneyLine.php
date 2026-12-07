<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * One journal line on a money account, as a module that matches money against a bank statement reads it (plan F3a, M2,
 * M3; MoneyLines): the line's id, its journal (id, number, entry date, and the source key the posting module gave it),
 * its side and amount on the account, and what it says (the line's memo, else its journal's description).
 *
 * `cancelled` is true for a line of a journal that has been reversed and for a line of that reversal, whatever posted
 * them (a fee payment's void, a bill payment's void, a transfer's void, a manual journal reversed): the two clear each
 * other and no bank statement shows either. `opening` is true for a line of the ledger's opening journal (kind opening,
 * L4): the old books' balance, which no statement line shows either, so it counts as cleared. `accountId` is the money
 * account the line is on.
 *
 * A cancelled line names its partner (plan F3b, the bounced cheque): `partnerId` is the line of the same account in the
 * reversal (for a line of the reversed journal) or in the reversed journal (for a line of a reversal), the mirror of
 * this line (a reversal keeps its original's line order), and `cancelledOn` is the day the reversal was posted, the
 * same for both lines: before that day only the original was in the books. Both are null for a line not cancelled.
 */
final readonly class MoneyLine
{
    public function __construct(
        public string $id,
        public string $journalId,
        public string $journalNo,
        public CarbonImmutable $entryDate,
        public string $sourceType,
        public string $sourceId,
        public string $sourceEvent,
        public Side $side,
        public Money $amount,
        public string $description,
        public bool $cancelled,
        public bool $opening,
        public string $accountId,
        public ?string $partnerId = null,
        public ?CarbonImmutable $cancelledOn = null,
    ) {}
}
