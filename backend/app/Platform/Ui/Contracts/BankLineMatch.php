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
     * is not one the signed-in person may still match here (the module off, no permission, matched meanwhile), so the
     * form finishes as it does without a line.
     */
    public function afterSave(string $lineId, string $sourceType, string $sourceId, CarbonImmutable $entryDate, Money $amount): ?BankLineMatched;

    /**
     * The ledger account id of statement line $lineId's bank, when the line is one the signed-in person may still match
     * here (as afterSave() asks): the form opened from it records on that bank only (live re-test N6). Null otherwise,
     * and the form takes any account, as it does without a line.
     */
    public function bankOf(string $lineId): ?string;
}
