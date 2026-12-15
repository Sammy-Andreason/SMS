<?php

declare(strict_types=1);

namespace App\Modules\Fees\Posting;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * P25 (pilot plan B2.3; the pilot spec's P19): a security deposit the school already held for a student in the old
 * books on the switch-over date, as an opening deposit (a deposit of kind and method `opening`, into no money
 * account). Opening balance equity (3900) is debited the amount, and Security deposits held credited for the student:
 * money held for them on the switch-over date, never money received in these books. An opening journal (`kind =
 * opening`), dated the switch-over date and keyed as P24 is (`fees.deposit`, the deposit's id, `recorded`), so it is
 * posted once and VoidDeposit reverses it as any deposit's.
 */
final class OpeningDeposit
{
    public static function request(string $depositId, string $studentId, Money $amount, CarbonImmutable $switchOver, string $description): PostingRequest
    {
        return new PostingRequest($switchOver, $description, DepositReceived::SOURCE_TYPE, $depositId, DepositReceived::EVENT, [
            new PostingLine(AccountRef::mapping(ChartAccounts::OPENING_EQUITY), Side::Debit, $amount),
            new PostingLine(AccountRef::mapping(DepositReceived::HELD), Side::Credit, $amount, new PartyRef(PartyKind::Student, $studentId)),
        ], PostingKind::Opening);
    }
}
