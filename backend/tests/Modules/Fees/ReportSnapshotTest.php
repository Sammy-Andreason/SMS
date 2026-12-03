<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Reports\FeeReports;
use App\Platform\Reporting\Actions\ExportReport;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\FeeRace;

/*
 * The fee reports exported as production exports them (C14 review M3): on a real connection with no test transaction
 * around it, so ReportOutput reads the rows in its own REPEATABLE READ, READ ONLY snapshot, where a write or a row lock
 * would fail. Committed data, purged after (FeeRace, the second-connection pattern).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('exports every fee report under the real read-only snapshot', function (): void {
    FeeRace::run(function (FeeRace $r): void {
        app(GenerateDues::class)->handle($r->enrolment('Pema')->id, CarbonImmutable::parse('2026-04-01'));
        expect(DB::transactionLevel())->toBe(0);
        $snapshots = 0;
        DB::listen(function ($query) use (&$snapshots): void {
            $snapshots += str_contains($query->sql, 'repeatable read, read only') ? 1 : 0;
        });

        foreach (FeeReports::KEYS as $key) {
            foreach (ReportFormat::cases() as $format) {
                $params = FeeReports::resolve($key, $key === FeeReports::INCOME ? ['from' => '2026-03-01', 'to' => '2026-11-30'] : []);
                expect(strlen(app(ExportReport::class)->now(app(ReportRegistry::class)->get($key), $params, $format)))->toBeGreaterThan(100);
            }
        }

        // Each export read its rows in a snapshot of its own.
        expect($snapshots)->toBe(count(FeeReports::KEYS) * 2);
    });
});
