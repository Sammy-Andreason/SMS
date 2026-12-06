<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Contracts;

use App\Platform\Http\FieldError;
use Carbon\CarbonImmutable;

/**
 * Whether the current school has finished Books setup (B6): its first financial year, the chart and the named bank
 * accounts, and its switch-over date (D46), all written in one transaction. Modules that need the ledger ask it in
 * their own readiness (Fees in C1).
 */
interface BooksSetup
{
    public function isComplete(): bool;

    /**
     * The first day the school's books are kept here; null until setup is complete. Never a stand-in date, so a
     * check "not before the switch-over date" (D19) cannot pass for a school that has not finished setup.
     */
    public function switchOverDate(): ?CarbonImmutable;

    /**
     * The one check of the day a money document is dated (a petty cash voucher, a transfer, a bank adjustment): refused
     * with $future when it is after the school's today, with $beforeSwitchOver when it is before the switch-over date;
     * books not set up is the ledger's own refusal (`form`, `ledger.books.not_set_up`).
     *
     * @throws FieldError
     */
    public function assertEntryDay(CarbonImmutable $day, FieldError $future, FieldError $beforeSwitchOver): void;
}
