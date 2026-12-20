<?php

declare(strict_types=1);

namespace App\Modules\Payables\Support;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Payables\Models\Bill;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * What the bill screens say of the day a bill is posted on (full test walk 2, Major 5). A bill is posted on its bill
 * date while that month is open, else on the day it is approved, the bill date kept for ageing (DecidesBills::approve(),
 * design 5.4). That is the design, so nothing is refused: the screens say it instead, before the bill is approved
 * (notice()) and after (posted()). A plain read; the approval decides the day under its own locks.
 */
final readonly class BillPostingDay
{
    public function __construct(private Periods $periods, private BooksSetup $books, private SchoolClock $clock) {}

    /**
     * For a bill not yet approved, dated $billDate (a date as typed, or a bill's): the notice that its month is closed
     * and it will be posted on today's date; null while that month is open, for a date after today or before the
     * switch-over date (refused at submit), while today's month is closed too (the approval is refused) and for a text
     * that is no date.
     */
    public function notice(string|CarbonInterface $billDate): ?string
    {
        if (is_string($billDate) && ! FieldInput::isDate($billDate)) {
            return null;
        }
        $day = CarbonImmutable::parse(is_string($billDate) ? $billDate : $billDate->toDateString());
        $today = $this->clock->today();
        // Compared as calendar days: the school's today carries the school's time zone.
        if ($day->toDateString() > $today->toDateString() || $this->periods->isOpen($day)) {
            return null;
        }
        // Nothing is promised that would be refused (full test fix review M3): a date before the books begin is
        // refused at submit, and with today's month closed too the approval is refused.
        $switchOver = $this->books->switchOverDate();
        if ($switchOver === null || $day->toDateString() < $switchOver->toDateString() || ! $this->periods->isOpen($today)) {
            return null;
        }

        return (string) __('payables.bill.closed_month_notice', self::words($day, $today));
    }

    /**
     * For an approved bill posted on another day than its bill date: $key's sentence naming the bill's month and the day
     * it was posted on; null for one posted on its bill date, not posted, or an opening bill (in the books as of the
     * switch-over date by design).
     */
    public static function posted(Bill $bill, string $key): ?string
    {
        if ($bill->is_opening || $bill->entry_date === null || $bill->entry_date->toDateString() === $bill->bill_date->toDateString()) {
            return null;
        }

        return (string) __($key, self::words($bill->bill_date, $bill->entry_date));
    }

    /** @return array{month: string, date: string} */
    private static function words(CarbonInterface $billDate, CarbonInterface $postedOn): array
    {
        return ['month' => $billDate->translatedFormat('F Y'), 'date' => $postedOn->translatedFormat(Column::DATE_FORMAT)];
    }
}
