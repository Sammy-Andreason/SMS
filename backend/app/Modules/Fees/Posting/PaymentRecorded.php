<?php

declare(strict_types=1);

namespace App\Modules\Fees\Posting;

use App\Modules\Fees\Calculation\AllocationResult;
use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * P6 (design 4.4): a payment recorded, in one journal. The deposit account (the bank or cash it was paid into) is
 * debited the whole amount, in one line, the line a bank statement line matches; and for each student of the
 * payment, Fees receivable is credited what was allocated to their charges at receipt, and Fees received in advance
 * the rest (D16), each for that student. A credit of nothing is left out. The amount received is never income by
 * itself: it only moves receivable or advance. Dated the payment's entry date, and keyed (`fees.payment`, the
 * payment's id, `recorded`, A10), so the journal is posted once.
 */
final class PaymentRecorded
{
    public const string SOURCE_TYPE = 'fees.payment';

    public const string EVENT = 'recorded';

    /** The ledger mapping of Fees received in advance (a student-party control account). */
    public const string ADVANCE = 'fees.advance';

    /**
     * @param  array<string, AllocationResult>  $byStudent  each student's part of the payment, by student id, in line order
     */
    public static function request(string $paymentId, string $depositAccountId, Money $amount, CarbonImmutable $entryDate, string $description, array $byStudent): PostingRequest
    {
        $credits = [];
        foreach ($byStudent as $studentId => $result) {
            $party = new PartyRef(PartyKind::Student, $studentId);
            foreach ([ChargeIssued::RECEIVABLE => $result->allocated(), self::ADVANCE => $result->advance] as $mapping => $credit) {
                if ($credit->isPositive()) {
                    $credits[] = new PostingLine(AccountRef::mapping($mapping), Side::Credit, $credit, $party);
                }
            }
        }

        return new PostingRequest($entryDate, $description, self::SOURCE_TYPE, $paymentId, self::EVENT, [
            new PostingLine(AccountRef::id($depositAccountId), Side::Debit, $amount),
            ...$credits,
        ]);
    }
}
