<?php

declare(strict_types=1);

namespace App\Modules\Fees\Posting;

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * P24 (pilot plan B2.2a; the pilot spec's P18): a security deposit received. The money account it was paid into (the
 * bank, or cash on hand) is debited, in one line, the line a bank statement line matches; Security deposits held is
 * credited for the student. The family's money held, a liability: never income, never fees owed or advance. Dated the
 * deposit's entry date, and keyed (`fees.deposit`, the deposit's id, `recorded`), so the journal is posted once.
 */
final class DepositReceived
{
    public const string SOURCE_TYPE = 'fees.deposit';

    public const string EVENT = 'recorded';

    /** The ledger mapping of Security deposits held (a student-party control account, 2400 in the template). */
    public const string HELD = 'fees.deposit';

    public static function request(string $depositId, string $studentId, string $moneyAccountId, Money $amount, CarbonImmutable $entryDate, string $description): PostingRequest
    {
        return new PostingRequest($entryDate, $description, self::SOURCE_TYPE, $depositId, self::EVENT, [
            new PostingLine(AccountRef::id($moneyAccountId), Side::Debit, $amount),
            new PostingLine(AccountRef::mapping(self::HELD), Side::Credit, $amount, new PartyRef(PartyKind::Student, $studentId)),
        ]);
    }
}
