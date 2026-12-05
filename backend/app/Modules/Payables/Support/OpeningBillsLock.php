<?php

declare(strict_types=1);

namespace App\Modules\Payables\Support;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\PostingRefused;
use App\Platform\Http\FieldError;
use Carbon\CarbonImmutable;

/**
 * Whether suppliers' opening bills may still be entered (design 3.16, D46; plan E2b), the one rule of it in Payables:
 * only while the switch-over month is open, and never before Books setup. The screen asks isLocked(); RecordOpeningBill
 * takes lockOpen() inside its transaction. (Voiding one recorded is not held to it: its reversal lands on today once
 * that month is closed, ruling I1.)
 */
final readonly class OpeningBillsLock
{
    public function __construct(private BooksSetup $books, private Periods $periods) {}

    /** The books' switch-over date, or null before Books setup. */
    public function switchOver(): ?CarbonImmutable
    {
        return $this->books->switchOverDate();
    }

    /** Whether entry is locked: no switch-over date yet, or its month not open. */
    public function isLocked(): bool
    {
        $switchOver = $this->switchOver();

        return $switchOver === null || ! $this->periods->isOpen($switchOver);
    }

    /**
     * The switch-over date, its month held open until the transaction ends (Periods::lockOpen, plan lock order step 6).
     * Refused before Books setup (`form|ledger.books.not_set_up`) and when the month is closed, also when a close got
     * to it first (`form|payables.opening.locked`, review m8: never the ledger's generic refusal).
     */
    public function lockOpen(): CarbonImmutable
    {
        $switchOver = $this->switchOver() ?? throw new FieldError('form', 'ledger.books.not_set_up');
        try {
            $this->periods->lockOpen($switchOver);
        } catch (PostingRefused) {
            throw new FieldError('form', 'payables.opening.locked');
        }

        return $switchOver;
    }
}
