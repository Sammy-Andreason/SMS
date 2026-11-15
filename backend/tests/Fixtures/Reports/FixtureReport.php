<?php

declare(strict_types=1);

namespace Tests\Fixtures\Reports;

use App\Platform\Money\Money;
use App\Platform\Reporting\Actions\RunReport;
use App\Platform\Reporting\Contracts\Report;
use App\Platform\Reporting\Models\ReportRun;
use App\Platform\Reporting\ReportStatus;
use App\Platform\Ui\Table\Column;
use RuntimeException;

/**
 * A report of `count` made-up rows (params), each a name, an amount, a count and a note, for the reporting tests.
 * Registered by the fixture `fixture` module (Fixtures::THINGS_MANIFEST); exporting it needs fixture.things.create,
 * which the principal does not hold. A negative count throws, as a report that fails would;
 * ABANDONED_WHILE_RUNNING fails the running run under its worker first.
 */
class FixtureReport implements Report
{
    public const string KEY = 'fixture.things';

    /** The count whose rows() first abandons every running run of the school. */
    public const int ABANDONED_WHILE_RUNNING = -2;

    public function key(): string
    {
        return self::KEY;
    }

    public function title(): string
    {
        return 'fixture.report.title';
    }

    /** @param  array<string, mixed>  $params */
    public function period(array $params): string
    {
        return 'March 2026';
    }

    public function columns(): array
    {
        return [
            Column::make('name', 'fixture.report.name'),
            Column::make('amount', 'fixture.report.amount'),
            Column::make('count', 'fixture.report.count'),
            Column::make('note', 'fixture.report.note'),
        ];
    }

    public function rows(array $params): iterable
    {
        $count = is_int($params['count'] ?? null) ? $params['count'] : 3;
        if ($count === self::ABANDONED_WHILE_RUNNING) {
            // As if the job's failed() fired while this worker was still at work: the run is failed under it.
            foreach (ReportRun::query()->where('status', ReportStatus::Running)->get() as $run) {
                app(RunReport::class)->abandon($run->id, new RuntimeException('stopped'));
            }
            $count = 2;
        }
        if ($count < 0) {
            throw new RuntimeException('A secret detail the run must not keep.');
        }

        for ($i = 1; $i <= $count; $i++) {
            yield [
                'name' => "Student {$i}",
                'amount' => Money::chhetrum(1_400_050 * $i),
                'count' => $i,
                'note' => $i === 1 ? '=1+1' : null,
            ];
        }
    }

    public function permission(): string
    {
        return 'fixture.things.create';
    }
}
