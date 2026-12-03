<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\Periods;
use App\Platform\Http\FieldError;
use Carbon\CarbonImmutable;

/**
 * Whether student opening balances may still be entered (C15, design 7.1), the one rule of it: only while the
 * switch-over month (D46) is open; locked once it is closed, and before Books setup. The Actions, both import jobs and
 * the screen ask it (simplify #9). And the bounds of an original due date (review M8): from 2000 to the switch-over
 * date (arrears are what was owed by then).
 */
final readonly class OpeningBalancesLock
{
    /** The earliest original due date taken: an older one is a typing mistake (`0026` for `2026`). */
    public const string EARLIEST_DUE_ON = '2000-01-01';

    public function __construct(private BooksSetup $books, private Periods $periods) {}

    public function switchOver(): ?CarbonImmutable
    {
        return $this->books->switchOverDate();
    }

    /** Whether entry is locked: no switch-over date yet, or its month ($switchOver, when already read) not open. */
    public function isLocked(?CarbonImmutable $switchOver = null): bool
    {
        $switchOver ??= $this->switchOver();

        return $switchOver === null || ! $this->periods->isOpen($switchOver);
    }

    /**
     * The switch-over date, its month open; refused before Books setup (`form`, `ledger.books.not_set_up`) and once
     * the month is closed (`form`, `fees.opening.locked`).
     */
    public function open(): CarbonImmutable
    {
        $switchOver = $this->switchOver() ?? throw new FieldError('form', 'ledger.books.not_set_up');

        return $this->isLocked($switchOver) ? throw new FieldError('form', 'fees.opening.locked') : $switchOver;
    }

    /** Whether $dueOn may be an original due date for books switched over on $switchOver. */
    public static function dueOnTaken(CarbonImmutable $dueOn, CarbonImmutable $switchOver): bool
    {
        $day = CalendarDay::of($dueOn)->toDateString();

        return $day >= self::EARLIEST_DUE_ON && $day <= CalendarDay::of($switchOver)->toDateString();
    }
}
