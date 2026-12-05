<?php

declare(strict_types=1);

namespace App\Modules\Payables\Support;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\Periods;
use Carbon\CarbonImmutable;

/**
 * Whether suppliers' opening bills may still be entered (design 3.16, D46; plan E2b), for the opening bills screen,
 * which may not ask the ledger itself: only while the switch-over month is open, and never before Books setup.
 * RecordOpeningBill and VoidBill ask the ledger the same inside their transactions.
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
}
