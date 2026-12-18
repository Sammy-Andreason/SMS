<?php

declare(strict_types=1);

namespace App\Modules\Fees\Documents;

use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Queries\PlanDiscountOffers;
use App\Modules\Fees\Queries\Statement;
use App\Modules\Fees\Queries\StatementRow;
use App\Modules\Fees\Queries\StudentStatement;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\People\Models\Student;
use App\Platform\Reporting\PdfRenderer;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;

/**
 * A student's fee statement as a PDF (design 7.1, 8.1; C12), A4: the student and admission number, the period, the
 * balance brought forward, every row (Queries\StudentStatement) with its running balance, the closing balance, and the
 * tie-out to the books: what the books say is owed and held in advance, the one less the other, and the difference,
 * which must be nothing; then, while the student holds a security deposit, one line of what is held, outside the
 * balance (R26, pilot plan B2.6); and, while a plan discount can still be earned today (pilot plan F2.4), each charge's
 * offer (ruling C-10: the statement shows it owed at full price) and what to pay by when, once per last day and rate.
 * Never stored: it is the books as they are when printed.
 */
final readonly class StatementPdf
{
    public const string VIEW = 'fees::pdf.statement';

    public function __construct(private PdfRenderer $renderer, private ChartAccounts $accounts, private PartyBalances $balances) {}

    public function render(Student $student, ?CarbonImmutable $from = null, ?CarbonImmutable $to = null): string
    {
        return $this->renderer->render(self::VIEW, $this->contents(StudentStatement::for($student, $from, $to)));
    }

    /**
     * The view's data, from the statement.
     *
     * @return array{title: string, period: string, student: string, admissionNo: string, opening: string, rows: list<array{on: string, description: string, memo: bool, debit: string, credit: string, balance: string}>, closing: string, receivable: string, advance: string, ledger: string, difference: string, ties: bool, usable: string|null, deposit: string|null, offers: list<string>, hints: list<string>}
     */
    public function contents(Statement $statement): array
    {
        $day = fn (?CarbonImmutable $on): string => $on === null ? '' : $on->translatedFormat(Column::DATE_FORMAT);
        $today = app(SchoolClock::class)->today();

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
            'deposit' => $this->deposit($statement),
            'offers' => array_values(array_map(fn (array $offer): string => (string) __('fees.statement.offer', ['charge' => $offer['description'], 'offer' => PlanDiscountOffers::text($offer['offer'], $offer['by'])]),
                PlanDiscountOffers::live([$statement->student->id], $today))),
            'hints' => array_map(PlanDiscountOffers::hint(...), PlanDiscountOffers::forStudent($statement->student->id, $today)),
        ];
    }

    /**
     * "Security deposit held: Nu. ..." (pilot plan B2.6, R26): what the books hold of the student's deposit at the
     * statement's last day, outside the balance; null when nothing is held or the school has no deposits account.
     */
    private function deposit(Statement $statement): ?string
    {
        if ($this->accounts->idForMapping(DepositReceived::HELD) === null) {
            return null;
        }
        $held = $this->balances->balance(DepositReceived::HELD, PartyKind::Student, $statement->student->id, $statement->to);

        return $held->isPositive() ? (string) __('fees.statement.deposit', ['amount' => $held->format()]) : null;
    }
}
