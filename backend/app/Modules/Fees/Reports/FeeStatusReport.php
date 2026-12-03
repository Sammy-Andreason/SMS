<?php

declare(strict_types=1);

namespace App\Modules\Fees\Reports;

use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Queries\FeeStatus;
use App\Modules\Fees\Queries\FeeStatusFilter;
use App\Modules\Fees\Queries\FeeStatusRow;
use App\Platform\Money\Money;
use App\Platform\Reporting\Contracts\Report;
use App\Platform\Ui\Table\Column;

/**
 * Fee status as the screen shows it (design 7.1, Export; C12): the level the filters choose (FeeStatusFilter::from(),
 * which checks every param), a row per class, section or student, then the total; for the whole school, the
 * reconciliation to the books under it (review I4). The period says the year, since the figures are that year's. For
 * whoever may see fee status (fees.status.view): support and the school admin read it too (D33).
 */
final class FeeStatusReport implements Report
{
    public const string KEY = 'fees.status';

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'fees.status.title';
    }

    public function period(array $params): string
    {
        $filter = FeeStatusFilter::from($params);
        if ($filter === null) {
            return (string) __('fees.status.no_year');
        }
        $parts = [(string) __('fees.status.for_year', ['year' => $filter->year()->name])];
        $section = $filter->section();
        if ($section !== null) {
            $parts[] = $section->label();
        } elseif ($filter->schoolClass() !== null) {
            $parts[] = $filter->schoolClass()->name;
        }
        if ($filter->status !== null) {
            $parts[] = (string) __('fees.status.filter.'.$filter->status);
        }
        if ($filter->plan !== null) {
            $parts[] = (string) __('fees.plan.'.$filter->plan);
        }

        return implode(' · ', $parts);
    }

    public function columns(): array
    {
        return [Column::make('name', 'fees.status.column.name'), Column::make('students', 'fees.status.column.students'), ...self::figureColumns()];
    }

    /**
     * The money columns, in FeeStatusRow::figures()' order: what the screen shows and the export writes (simplify #12).
     *
     * @return list<Column>
     */
    public static function figureColumns(): array
    {
        return [
            Column::make('charged', 'fees.status.column.charged'),
            Column::make('concessions', 'fees.status.column.concessions'),
            Column::make('written_off', 'fees.status.column.written_off'),
            Column::make('paid', 'fees.status.column.paid'),
            Column::make('outstanding', 'fees.status.column.outstanding'),
            Column::make('overdue', 'fees.status.column.overdue'),
            Column::make('advance', 'fees.status.column.advance'),
            Column::make('advance_usable', 'fees.status.column.advance_usable'),
        ];
    }

    public function rows(array $params): iterable
    {
        $filter = FeeStatusFilter::from($params);
        if ($filter === null) {
            return;
        }
        $table = FeeStatus::table($filter);
        foreach ([...$table->rows, $table->total] as $row) {
            yield self::row($row);
        }
        $reconciliation = $table->reconciliation;
        if ($reconciliation !== null) {
            yield self::line('fees.status.reconcile.other_outstanding', $reconciliation->otherOutstanding, 'outstanding');
            yield self::line('fees.status.reconcile.books_receivable', $reconciliation->booksReceivable, 'outstanding');
            yield self::line('fees.status.reconcile.other_advance', $reconciliation->otherAdvance, 'advance');
            yield self::line('fees.status.reconcile.books_advance', $reconciliation->booksAdvance, 'advance');
        }
    }

    /** @return array<string, scalar|Money|null> */
    private static function row(FeeStatusRow $row): array
    {
        return ['name' => $row->label, 'students' => $row->students, ...$row->figures()];
    }

    /** @return array<string, scalar|Money|null> a reconciliation line: its label and its one figure under $column */
    private static function line(string $label, Money $amount, string $column): array
    {
        return ['name' => (string) __($label), 'students' => null, $column => $amount];
    }

    public function permission(): string
    {
        return FeesPermission::STATUS_VIEW;
    }
}
