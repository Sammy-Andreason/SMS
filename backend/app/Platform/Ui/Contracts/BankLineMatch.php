<?php

declare(strict_types=1);

namespace App\Platform\Ui\Contracts;

use App\Platform\Money\Money;
use App\Platform\Ui\BankLineMatched;
use Carbon\CarbonImmutable;

/**
 * The module that keeps bank statements (Banking) matches a document another module's form recorded from one of its
 * statement lines (live test M4: Record payment and Pay bills opened from the Reconcile screen through `bankLineLinks`),
 * so neither module names the other. Bound by that module's provider; BankLines asks it when it is bound.
 */
interface BankLineMatch
{
    /**
     * After the form opened from statement line $lineId saved the document $sourceType $sourceId (its amount $amount,
     * entered in the books on $entryDate): its entry on the line's bank matched to the line, and where the person goes
     * next with what they are told there (that it was matched, matched in part, or why it was not). Null when the line
     * is not one the signed-in person may still match here (the module off, no permission, matched already), so the
     * form finishes as it does without a line. The Action that records the document asks it under hold()'s lock
     * (BankLines::match()); a form asks it itself only for a save that was a double submit, its document recorded before.
     */
    public function afterSave(string $lineId, string $sourceType, string $sourceId, CarbonImmutable $entryDate, Money $amount): ?BankLineMatched;

    /**
     * The ledger account id of statement line $lineId's bank, when the line is one the signed-in person may still match
     * here (as afterSave() asks): the form opened from it records on that bank only (live re-test N6). Null otherwise,
     * and the form takes any account, as it does without a line.
     */
    public function bankOf(string $lineId): ?string;

    /**
     * Inside the caller's transaction, before its month and its number: the bank of statement line $lineId locked (the
     * lock every match takes, held to the transaction's end), and the line's bank's ledger account id when the line may
     * still be matched here, as bankOf() says. A line the signed-in person may match but that is matched or set aside
     * already is refused (`form|ui.bank_line.done`, live re-test N9). Null for any other line (none of the school's, the
     * module off, no permission): the save is a plain one.
     */
    public function hold(string $lineId): ?string;

    /**
     * When statement line $lineId is one the signed-in person may match but is matched or set aside already (live
     * re-test N9): where to go back to it (its bank's Reconcile screen). Null otherwise.
     */
    public function done(string $lineId): ?BankLineMatched;
}
