<?php

declare(strict_types=1);

namespace App\Platform\Reporting;

use App\Platform\Money\Money;
use App\Platform\Reporting\Contracts\Report;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A report as a file's bytes in a format: Excel through ExcelWriter, PDF through PdfRenderer's table view. Used
 * by ExportReport (in the request) and RunReport (in the job), so both give the same file.
 *
 * In the PDF a Money cell is `Nu. 14,000.00` and, like a number, right-aligned; a column whose first value is a
 * number is right-aligned in its header too. More than six columns print landscape.
 *
 * The rows are read in one snapshot (REPEATABLE READ, READ ONLY), so a report built from several queries (income by
 * head tied to the ledger) never shows a payment recorded mid-run in one query and not another. The isolation level
 * can be set only on a top-level transaction: inside a caller's transaction (none in production; the tests' wrapper)
 * the rows are read as that transaction reads.
 */
final readonly class ReportOutput
{
    private const int PORTRAIT_COLUMNS = 6;

    public function __construct(private ExcelWriter $excel, private PdfRenderer $pdf) {}

    /**
     * @param  array<string, mixed>  $params
     * @param  string|null  $printedBy  who printed it, when nobody is signed in (a job)
     */
    public function bytes(Report $report, array $params, ReportFormat $format, ?string $printedBy = null): string
    {
        return match ($format) {
            // The workbook streams the rows as it writes them, so the snapshot spans the writing.
            ReportFormat::Xlsx => self::inSnapshot(fn (): string => $this->excel->write($report, $params)),
            ReportFormat::Pdf => $this->pdf($report, $params, $printedBy),
        };
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $read
     * @return TResult
     */
    private static function inSnapshot(Closure $read): mixed
    {
        if (DB::transactionLevel() > 0) {
            return $read();
        }

        return DB::transaction(function () use ($read): mixed {
            DB::statement('set transaction isolation level repeatable read, read only');

            return $read();
        });
    }

    /**
     * The name a person downloads it under: the title, without path separators (made underscores), control or format
     * characters, and the format's extension.
     */
    public function filename(Report $report, ReportFormat $format): string
    {
        $title = trim((string) preg_replace('/[\p{Cc}\p{Cf}]/u', '', str_replace(['/', '\\'], '_', mb_scrub(__($report->title()), 'UTF-8'))));

        return ($title === '' ? 'report' : $title).'.'.$format->value;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function pdf(Report $report, array $params, ?string $printedBy): string
    {
        // A report always says what it covers; only another document (a receipt) may have no period.
        $period = $report->period($params);
        if ($period === '') {
            throw new InvalidArgumentException('A report needs its period.');
        }

        $columns = $report->columns();
        // Per column: whether its first value that is not null is a number. The rows are read in the snapshot; the
        // PDF is drawn after it.
        $numeric = [];
        $rows = self::inSnapshot(function () use ($report, $params, $columns, &$numeric): array {
            $rows = [];
            foreach ($report->rows($params) as $row) {
                $cells = [];
                foreach ($columns as $i => $column) {
                    $value = $row[$column->key] ?? null;
                    if ($value !== null) {
                        $numeric[$i] ??= ReportValue::isNumber($value);
                    }
                    $cells[] = [self::text($value), ReportValue::isNumber($value)];
                }
                $rows[] = $cells;
            }

            return $rows;
        });

        $headers = [];
        foreach ($columns as $i => $column) {
            $headers[] = [__($column->labelKey), $numeric[$i] ?? false];
        }

        return $this->pdf->render('reporting::pdf.table', [
            'title' => __($report->title()),
            'period' => $period,
            'printedBy' => $printedBy,
            'landscape' => count($columns) > self::PORTRAIT_COLUMNS,
            'headers' => $headers,
            'rows' => $rows,
        ]);
    }

    /** @param  scalar|Money|null  $value */
    private static function text(mixed $value): string
    {
        return match (true) {
            $value instanceof Money => $value->format(),
            is_bool($value) => __($value ? 'reports.yes' : 'reports.no'),
            $value === null => '',
            default => (string) $value,
        };
    }
}
