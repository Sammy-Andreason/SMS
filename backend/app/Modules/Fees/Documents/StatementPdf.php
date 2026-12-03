<?php

declare(strict_types=1);

namespace App\Modules\Fees\Documents;

use App\Modules\Fees\Queries\Statement;
use App\Modules\Fees\Queries\StatementRow;
use App\Modules\Fees\Queries\StudentStatement;
use App\Modules\People\Models\Student;
use App\Platform\Reporting\PdfRenderer;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;

/**
 * A student's fee statement as a PDF (design 7.1, 8.1; C12), A4: the student and admission number, the period, the
 * balance brought forward, every row (Queries\StudentStatement) with its running balance, the closing balance, and the
 * tie-out to the books: what the books say is owed and held in advance, the one less the other, and the difference,
 * which must be nothing. Never stored: it is the books as they are when printed.
 */
final readonly class StatementPdf
{
    public const string VIEW = 'fees::pdf.statement';

    public function __construct(private PdfRenderer $renderer) {}

    public function render(Student $student, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): string
    {
        return $this->renderer->render(self::VIEW, $this->contents(StudentStatement::for($student, $from, $to)));
    }

    /**
     * The view's data, from the statement.
     *
     * @return array{title: string, period: string, student: string, admissionNo: string, opening: string, rows: list<array{on: string, description: string, memo: bool, debit: string, credit: string, balance: string}>, closing: string, receivable: string, advance: string, ledger: string, difference: string, ties: bool, usable: string|null}
     */
    public function contents(Statement $statement): array
    {
        $day = fn (?CarbonImmutable $on): string => $on === null ? '' : $on->translatedFormat(Column::DATE_FORMAT);

        return [
            'title' => (string) __('fees.statement.title'),
            'period' => (string) __('fees.statement.period', ['from' => $statement->from === null ? __('fees.statement.first_row') : $day($statement->from), 'to' => $day($statement->to)]),
            'student' => $statement->student->fullName(),
            'admissionNo' => (string) $statement->student->admission_no,
            'opening' => $statement->opening->format(),
            'rows' => array_map(fn (StatementRow $row): array => [
                'on' => $day($row->on), 'description' => $row->description, 'memo' => $row->memo,
                'debit' => $row->debit->isZero() ? '' : $row->debit->format(), 'credit' => $row->credit->isZero() ? '' : $row->credit->format(), 'balance' => $row->balance->format(),
            ], $statement->rows),
            'closing' => $statement->closing->format(),
            'receivable' => $statement->receivable->format(),
            'advance' => $statement->advance->format(),
            'ledger' => $statement->ledger->format(),
            'difference' => $statement->difference->format(),
            'ties' => $statement->difference->isZero(),
            'usable' => $statement->usableAdvance === null || $statement->usableAdvance->equals($statement->advance) ? null : $statement->usableAdvance->format(),
        ];
    }
}
