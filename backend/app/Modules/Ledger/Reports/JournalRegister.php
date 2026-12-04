<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Reports;

use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\Queries\JournalReads;
use App\Modules\Ledger\Support\LedgerText;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;

/**
 * The journal register of a financial year (`year`; design 8.1, D42: the principal sees manual journals here): first
 * the proof (the numbers the journal counter handed out for the year, the journals listed, the numbers missing),
 * then every number in order with its journal, or marked missing. Read from the numbers the counter gave
 * (journal_seq), not the formatted journal_no, whose pattern the school may change. A year is a heavy export (the
 * screen queues it).
 */
final class JournalRegister extends LedgerReport
{
    public const string KEY = 'ledger.journal_register';

    public function period(array $params): string
    {
        $year = self::year($params);

        return $year === null ? '' : (string) __('ledger.register.year', ['year' => $year]);
    }

    public function columns(): array
    {
        return [
            Column::make('sequence', 'ledger.register.sequence'),
            Column::make('journal_no', 'ledger.general.journal'),
            Column::make('entry_date', 'ledger.general.date'),
            Column::make('kind', 'ledger.journals.kind'),
            Column::make('source', 'ledger.journals.source'),
            Column::make('description', 'ledger.general.description'),
            Column::make('total', 'ledger.journals.total'),
            Column::make('status', 'ledger.register.status'),
        ];
    }

    public function rows(array $params): iterable
    {
        $year = self::year($params);
        if ($year === null) {
            return;
        }

        $counts = JournalReads::registerCounts($year);
        foreach (['issued', 'listed', 'missing'] as $count) {
            yield ['description' => (string) __('ledger.register.'.$count), 'sequence' => $counts[$count]];
        }

        foreach (JournalReads::register($year, $counts['issued']) as $number) {
            yield $number->journal_no === null
                ? ['sequence' => $number->sequence, 'journal_no' => null, 'status' => (string) __('ledger.register.missing_number')]
                : [
                    'sequence' => $number->sequence,
                    'journal_no' => $number->journal_no,
                    'entry_date' => $number->entry_date === null ? null : LedgerText::day($number->entry_date),
                    'kind' => $number->kind === null ? null : LedgerText::kind(JournalKind::from($number->kind)),
                    'source' => $number->source_type === null ? null : LedgerText::source($number->source_type),
                    'description' => $number->description,
                    'total' => Money::chhetrum((int) $number->total_amount),
                    'status' => null,
                ];
        }
    }

    /**
     * The year $params name, if it is one of the school's ($years, read when not given); else the one today falls
     * in, else the latest.
     *
     * @param  array<string, mixed>  $params
     * @param  list<string>|null  $years
     */
    public static function year(array $params, ?array $years = null): ?string
    {
        $years ??= JournalReads::years();
        $year = $params['year'] ?? null;
        if (is_string($year) && in_array($year, $years, true)) {
            return $year;
        }

        $today = app(SchoolClock::class)->today()->toDateString();
        $current = FiscalYear::query()->where('starts_on', '<=', $today)->where('ends_on', '>=', $today)->value('name');

        return is_string($current) ? $current : ($years === [] ? null : $years[array_key_last($years)]);
    }
}
