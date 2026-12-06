<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * BooksSetup read from the setting `ledger.switch_over_date`: CompleteBooksSetup saves it last, in the same
 * transaction as the year, the chart and the bank accounts, so a school that has it has all of them.
 */
final readonly class LedgerBooksSetup implements BooksSetup
{
    public const string SWITCH_OVER_DATE = 'ledger.switch_over_date';

    public function __construct(private Settings $settings, private SchoolClock $clock) {}

    public function isComplete(): bool
    {
        return $this->switchOverDate() !== null;
    }

    public function switchOverDate(): ?CarbonImmutable
    {
        return $this->settings->dateOrNull(self::SWITCH_OVER_DATE);
    }

    public function assertEntryDay(CarbonImmutable $day, FieldError $future, FieldError $beforeSwitchOver): void
    {
        if ($day->toDateString() > $this->clock->today()->toDateString()) {
            throw $future;
        }
        $switchOver = $this->switchOverDate() ?? throw new FieldError('form', 'ledger.books.not_set_up');
        if ($day->toDateString() < $switchOver->toDateString()) {
            throw $beforeSwitchOver;
        }
    }
}
