<?php

declare(strict_types=1);

namespace App\Platform\Ui;

/**
 * A save from a bank statement line (a form opened through a manifest's `bankLineLinks`, or Banking's own "Create the
 * missing entry"), handed to the Action that records the document (live re-test N9). Inside its transaction the Action
 * holds the line (BankLines::hold(): the line's bank locked, a line matched or set aside already refused, its bank the
 * only one taken) and, once the document is posted, matches it to the line (BankLines::match()), leaving here what the
 * person is told and where they go next. The lock lasts until the match is made, so two saves from one line (two tabs,
 * or the browser's Back) never both record: the second waits for the first and finds the line matched.
 */
final class BankLineSave
{
    /** The line's bank (its ledger account id) once held; null while not held, or for a line the person may not match. */
    public ?string $bank = null;

    /** What the match says, and where to go next; null when the line was not held (the save is a plain one). */
    public ?BankLineMatched $matched = null;

    public function __construct(public readonly string $lineId) {}
}
