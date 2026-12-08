<?php

declare(strict_types=1);

namespace App\Platform\Reporting;

use App\Platform\Authorization\AccessContext;
use App\Platform\Money\Money;
use App\Platform\Reporting\Contracts\RendersOwnPdf;
use App\Platform\Reporting\Contracts\Report;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A report as a file's bytes in a format: Excel through ExcelWriter, PDF through PdfRenderer's table view. Used
 * by ExportReport (in the request) and RunReport (in the job), so both give the same file. A report that draws its own
 * PDF (RendersOwnPdf: the month-end pack) is asked for it, with the requester's access.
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

    /** The kinds of a statement's rows the PDF styles (`row_kind`, plan M14); any other value is printed plain. */
    private const array ROW_KINDS = ['heading', 'line', 'total'];

    public function __construct(private ExcelWriter $excel, private PdfRenderer $pdf) {}

    /**
     * @param  array<string, mixed>  $params
     * @param  string|null  $printedBy  who printed it, when nobody is signed in (a job)
     * @param  AccessContext|null  $access  the requester's access, when nobody is signed in (a job); else the request's
     *
     * @throws AuthorizationException for a report that draws its own PDF with no access to draw it for
     */
    public function bytes(Report $report, array $params, ReportFormat $format, ?string $printedBy = null, ?AccessContext $access = null): string
    {
        return match (true) {
            // The workbook streams the rows as it writes them, so the snapshot spans the writing.
            $format === ReportFormat::Xlsx => self::snapshot(fn (): string => $this->excel->write($report, $params)),
            $report instanceof RendersOwnPdf => $report->pdf($params, $access ?? AccessContext::current() ?? throw new AuthorizationException, $printedBy),
            default => $this->pdf($report, $params, $printedBy),
        };
    }

    /**
     * $report's rows for $params as a PDF table draws them, read in one snapshot: the headers (label, whether numeric),
     * each row's cells (text, whether numeric), each row's `row_kind` by index (heading, line or total, plan M14), and
     * whether it prints landscape (more than six columns). The month-end pack draws each of its reports from this.
     *
     * @param  array<string, mixed>  $params
     * @return array{headers: list<array{string, bool}>, rows: list<list<array{string, bool}>>, kinds: array<int, string>, landscape: bool}
     */
    public function table(Report $report, array $params): array
    {
        $columns = $report->columns();
        // Per column: whether its first value that is not null is a number. The rows are read in the snapshot; the
        // PDF is drawn after it.
        $numeric = [];
        // Each row's `row_kind` (a statement's heading, line or total, plan M14), by row index, when it has one.
        $kinds = [];
        $rows = self::snapshot(function () use ($report, $params, $columns, &$numeric, &$kinds): array {
            $rows = [];
            foreach ($report->rows($params) as $row) {
                $kind = $row['row_kind'] ?? null;
                if (in_array($kind, self::ROW_KINDS, true)) {
                    $kinds[count($rows)] = $kind;
                }
                $cells = [];
                foreach ($columns as $i => $column) {
                    $value = $row[$column->key] ?? null;
                    if ($value !== null) {
                        $numeric[$i] ??= ReportValue::isNumber($value);
                    }
                    $cells[] = [ReportValue::text($value), ReportValue::isNumber($value)];
                }
                $rows[] = $cells;
            }

            return $rows;
        });

        $headers = [];
        foreach ($columns as $i => $column) {
            $headers[] = [(string) __($column->labelKey), $numeric[$i] ?? false];
        }

        return ['headers' => $headers, 'rows' => $rows, 'kinds' => $kinds, 'landscape' => count($columns) > self::PORTRAIT_COLUMNS];
    }

    /**
     * $read in one REPEATABLE READ, READ ONLY snapshot (inside a caller's transaction, as that one reads): the export's,
     * and a screen's that shows a report's rows, so its counts and its rows agree (C14 review M6).
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $read
     * @return TResult
     */
    public static function snapshot(Closure $read): mixed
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

        $table = $this->table($report, $params);

        return $this->pdf->render('reporting::pdf.table', [
            'title' => __($report->title()),
            'period' => $period,
            'printedBy' => $printedBy,
            'landscape' => $table['landscape'],
            'headers' => $table['headers'],
            'rows' => $table['rows'],
            'kinds' => $table['kinds'],
        ]);
    }
}
