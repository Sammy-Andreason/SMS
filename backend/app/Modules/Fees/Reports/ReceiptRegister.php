<?php

declare(strict_types=1);

namespace App\Modules\Fees\Reports;

use App\Modules\Fees\Queries\ReceiptRegister as Register;
use App\Platform\Money\Money;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;

/**
 * The receipt register of a financial year (`year`; design 8.1, "proves no gaps"; C14 carry 6): first the proof
 * (numbers the counter issued, receipts listed, numbers missing, numbers on two receipts, receipts no pattern the
 * setting has held can read), then every number in order with its receipt (stands, voided, or a duplicate flagged) or
 * missing, then any receipt no pattern reads (Queries\ReceiptRegister). With such a receipt the year is not provable
 * (review I1): no number is called missing, and the proof says how many receipts it cannot read. A year's register is a heavy export: the screen queues it (report_runs).
 */
final class ReceiptRegister extends FeeReport
{
    public const string KEY = FeeReports::RECEIPT_REGISTER;

    public function period(array $params): string
    {
        return (string) __('fees.reports.register.year', ['year' => self::year($params) ?? '—']);
    }

    public function columns(): array
    {
        return [
            Column::make('sequence', 'fees.reports.column.sequence'),
            Column::make('name', 'fees.reports.column.receipt'),
            Column::make('entry_date', 'fees.reports.column.entry_date'),
            Column::make('student', 'fees.reports.column.student'),
            Column::make('method', 'fees.reports.column.method'),
            Column::make('amount', 'fees.reports.column.amount'),
            Column::make('status', 'fees.reports.column.status'),
        ];
    }

    public function rows(array $params): iterable
    {
        $name = self::year($params);
        $year = $name === null ? null : Register::year($name);
        if ($year === null) {
            return;
        }

        $counts = Register::counts($year);
        foreach (['issued', 'listed'] as $count) {
            yield ['name' => (string) __('fees.reports.register.'.$count), 'sequence' => $counts[$count]];
        }
        // A year with a receipt no pattern reads is not provable: no number is called missing (review I1).
        yield $counts['missing'] === null
            ? ['name' => (string) __('fees.reports.register.not_provable', ['count' => $counts['unread']]), 'sequence' => $counts['unread']]
            : ['name' => (string) __('fees.reports.register.missing'), 'sequence' => $counts['missing']];
        foreach (['duplicated', 'unread'] as $count) {
            yield ['name' => (string) __('fees.reports.register.'.$count), 'sequence' => $counts[$count]];
        }

        foreach (Register::numbers($year, withMissing: $counts['missing'] !== null) as $number) {
            yield match (true) {
                $number->receipt_no === null => ['sequence' => $number->sequence, 'name' => null, 'status' => (string) __('fees.reports.register.missing_number')],
                $number->copies > 1 => ['sequence' => $number->sequence, ...self::receipt($number, 'duplicate')],
                default => ['sequence' => $number->sequence, ...self::receipt($number, $number->voided ? 'voided' : 'stands')],
            };
        }

        foreach (Register::unread($year) as $receipt) {
            yield ['sequence' => null, ...self::receipt($receipt, 'unread_number')];
        }
    }

    /** @param  array<string, mixed>  $params */
    public static function year(array $params): ?string
    {
        $years = Register::years();
        $year = $params['year'] ?? null;

        return is_string($year) && in_array($year, $years, true) ? $year : (Register::currentYear() ?? ($years === [] ? null : $years[array_key_last($years)]));
    }

    /**
     * @param  object{receipt_no: string|null, entry_date: string|null, method: string|null, amount: int|null, voided: bool|null, students: string|null}  $receipt
     * @return array<string, scalar|Money|null>
     */
    private static function receipt(object $receipt, string $status): array
    {
        return [
            'name' => $receipt->receipt_no,
            'entry_date' => $receipt->entry_date === null ? null : FeeReports::dayText(CarbonImmutable::parse($receipt->entry_date)),
            'student' => $receipt->students,
            'method' => $receipt->method === null ? null : (string) __('fees.payment.method.'.$receipt->method),
            'amount' => Money::chhetrum((int) $receipt->amount),
            'status' => (string) __('fees.reports.register.'.$status),
        ];
    }
}
