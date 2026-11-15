<?php

declare(strict_types=1);

namespace App\Platform\Reporting\Contracts;

use App\Platform\Money\Money;
use App\Platform\Ui\Table\Column;

/**
 * A report a module offers for export (fees design 8.2): its columns and its rows for the given params, which the
 * screen chooses (a period, a class) and a queued run keeps in `report_runs.params`. Params are untrusted: they
 * come from the client's screen state, so rows() and period() must validate them (a known id of this school, a
 * date in range) and refuse anything else; ExportReport only checks they are a few short flat values. A module lists its reports in
 * its manifest (`reports`); ReportRegistry finds them by key. The same params always give the same rows, so a run
 * queued now and rendered later shows what the person asked for.
 *
 * Only a column's key and label are used: each row is keyed by the column keys. A Money cell is written as a number
 * in Excel and as `Nu. 14,000.00` in a PDF, right-aligned.
 */
interface Report
{
    /** "{module}.<name>", unique: what report_runs and the audit log record. */
    public function key(): string;

    /** Translation key of the report's title. */
    public function title(): string;

    /**
     * The period the rows cover, as printed on the PDF ("March 2026", "1 Mar 2026 to 31 Mar 2026").
     *
     * @param  array<string, mixed>  $params
     */
    public function period(array $params): string;

    /** @return list<Column> */
    public function columns(): array;

    /**
     * The rows. Read only: rows() must not write or take a row lock (no FOR UPDATE or FOR SHARE), since in
     * production it runs inside ReportOutput's REPEATABLE READ, READ ONLY transaction, where a write or a lock fails.
     *
     * @param  array<string, mixed>  $params
     * @return iterable<array<string, scalar|Money|null>>
     */
    public function rows(array $params): iterable;

    /** The permission that exports it, a registered one. */
    public function permission(): string;
}
