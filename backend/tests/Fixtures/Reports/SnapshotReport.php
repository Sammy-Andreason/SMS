<?php

declare(strict_types=1);

namespace Tests\Fixtures\Reports;

use App\Platform\Database\Rows;
use App\Platform\Reporting\Contracts\Report;
use App\Platform\Ui\Table\Column;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A report whose rows count the school's settings twice, and between the two reads another connection (`race_b`,
 * set up by the test) commits one more, as a payment recorded while a report is built from several queries. It
 * notes what each read saw. Not registered: ReportSnapshotTest hands it to ReportOutput itself.
 */
final class SnapshotReport implements Report
{
    /** @var list<int> */
    public array $seen = [];

    public function __construct(private readonly string $schoolId) {}

    public function key(): string
    {
        return 'fixture.snapshot';
    }

    public function title(): string
    {
        return 'fixture.report.title';
    }

    public function period(array $params): string
    {
        return 'March 2026';
    }

    public function columns(): array
    {
        return [Column::make('count', 'fixture.report.count')];
    }

    public function rows(array $params): iterable
    {
        $this->seen[] = self::settings();

        $other = DB::connection('race_b');
        $other->select("select set_config('app.school_id', ?, false)", [$this->schoolId]);
        $other->table('school_settings')->insert([
            'id' => (string) Str::uuid7(), 'school_id' => $this->schoolId, 'key' => 'race.'.count($this->seen), 'value' => 'true',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->seen[] = self::settings();

        return array_map(fn (int $count): array => ['count' => $count], $this->seen);
    }

    public function permission(): string
    {
        return 'fixture.things.create';
    }

    public static function settings(): int
    {
        return Rows::int(DB::selectOne('select count(*) as n from school_settings'), 'n');
    }
}
