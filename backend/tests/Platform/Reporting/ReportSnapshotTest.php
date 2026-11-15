<?php

declare(strict_types=1);

use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportOutput;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Reports\SnapshotReport;
use Tests\Support\RaceConnection;

/*
 * Two connections, outside the test's wrapping transaction (the isolation level can only be set on a top-level
 * transaction, so inside the wrapper ReportOutput reads as the caller's transaction does). Built at level 0, every
 * read of rows() sees one snapshot: the row the other connection committed in between is in neither.
 */
it('reads a report\'s rows in one snapshot, in either format', function (ReportFormat $format): void {
    $school = null;

    try {
        RaceConnection::open();
        config(['database.connections.race_b' => RaceConnection::settings()]);
        $school = School::factory()->create();
        app(CurrentSchool::class)->set($school);
        expect(DB::transactionLevel())->toBe(0);

        $report = new SnapshotReport($school->id);
        app(ReportOutput::class)->bytes($report, [], $format);

        expect($report->seen)->toBe([0, 0])
            // Committed all the same: the next read, a new transaction, sees it.
            ->and(SnapshotReport::settings())->toBe(1);
    } finally {
        DB::purge('race_b');
        RaceConnection::close($school, fn () => DB::table('school_settings')->delete());
    }
})->with([
    'xlsx' => [ReportFormat::Xlsx],
    'pdf' => [ReportFormat::Pdf],
]);
