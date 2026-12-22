<?php

declare(strict_types=1);

namespace App\Modules\Fees\Reports;

use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Queries\OutstandingAgeing;
use App\Modules\Fees\Queries\PlanDiscountOffers;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;

/**
 * Outstanding by class with ageing (design 8.1, "the under-a-minute report"; C14): a row per class of what is owed
 * now on its charges, not yet due and by days past the due day plus the grace days (OutstandingAgeing), then the
 * total, then the books' Fees receivable (PartyBalances, every student) and the difference, which must be nothing.
 * As of today only (ruling): what is owed and its age are today's figures; an as-of outstanding is the student
 * statement's. Beside a class, what its pay-by charges, owed at full price, would be less if paid in time
 * (PlanDiscountOffers::byClass(); pilot plan F2.4, ruling C-10).
 */
final class OutstandingByClass extends FeeReport
{
    public const string KEY = FeeReports::OUTSTANDING_BY_CLASS;

    public function period(array $params): string
    {
        return (string) __('fees.reports.as_of', ['day' => FeeReports::dayText(app(SchoolClock::class)->today())]);
    }

    public function columns(): array
    {
        return [
            Column::make('name', 'fees.reports.column.class'),
            ...array_map(fn (string $key): Column => Column::make($key, 'fees.reports.column.'.$key), OutstandingAgeing::COLUMNS),
            Column::make('outstanding', 'fees.reports.column.outstanding'),
            Column::make('discount_offer', 'fees.reports.column.discount_offer'),
        ];
    }

    public function rows(array $params): iterable
    {
        $totals = array_fill_keys([...OutstandingAgeing::COLUMNS, 'outstanding'], Money::zero());
        $today = app(SchoolClock::class)->today();
        $offers = PlanDiscountOffers::byClass($today);
        foreach (OutstandingAgeing::byClass($today) as $class) {
            yield ['name' => $class['name'], ...$class['figures'], 'discount_offer' => $offers[$class['class_id']] ?? null];
            foreach ($class['figures'] as $column => $amount) {
                $totals[$column] = $totals[$column]->plus($amount);
            }
        }
        yield ['name' => (string) __('fees.reports.total'), ...$totals];

        $books = Money::sum(app(PartyBalances::class)->balances(ChargeIssued::RECEIVABLE, PartyKind::Student));
        yield ['name' => (string) __('fees.reports.books_receivable'), 'outstanding' => $books];
        yield ['name' => (string) __('fees.reports.difference'), 'outstanding' => $totals['outstanding']->minusAllowingNegative($books)];
    }
}
