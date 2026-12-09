<?php

declare(strict_types=1);

use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Reporting\Actions\ExportReport;
use App\Platform\Reporting\Actions\RunReport;
use App\Platform\Reporting\Jobs\RunReportJob;
use App\Platform\Reporting\Models\ReportRun;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportOutput;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Reporting\ReportStatus;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Fixtures\Livewire\FixtureExportTable;
use Tests\Fixtures\Reports\FixtureReport;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;

beforeEach(function (): void {
    Fixtures::enable();
});

afterEach(function (): void {
    ActsInSchool::none();
});

it('an export is audited', function (): void {
    [$school] = twoSchools();
    $user = ActsInSchool::setupAdmin($school);

    // A small export comes back in the request.
    Livewire::test(FixtureExportTable::class)
        ->assertSeeHtml('wire:click="export(\'xlsx\')"')
        ->call('export', 'xlsx')
        ->assertFileDownloaded();

    $event = AuditEvent::query()->where('action', 'reports.exported')->sole();
    expect($event->actor_user_id)->toBe($user->id)
        ->and($event->after)->toEqual(['report' => FixtureReport::KEY, 'params' => ['count' => 3], 'format' => 'xlsx'])
        ->and(ReportRun::query()->count())->toBe(0);

    // A heavy one is a run, queued, audited on the run; the screen polls until its file is ready.
    Queue::fake();
    $component = Livewire::test(FixtureExportTable::class)->set('count', 80)->call('export', 'pdf');
    $run = ReportRun::query()->sole();
    expect($run->status)->toBe(ReportStatus::Queued)
        ->and($run->requested_by_user_id)->toBe($user->id)
        ->and($run->params)->toBe(['count' => 80])
        ->and($component->get('exportRunId'))->toBe($run->id);
    $component->assertSeeHtml('wire:poll')->assertSee(__('ui.export.preparing'))->assertDontSee(__('ui.export.still_waiting'));
    // Still queued two minutes on (no worker running): it says so, and who to ask (live test M12).
    $frozen = Carbon::getTestNow();
    Carbon::setTestNow(now()->addMinutes(2)->addSecond());
    $component->call('$refresh')->assertSeeHtml('wire:poll')->assertSee(__('ui.export.still_waiting'));
    Carbon::setTestNow($frozen);

    $heavy = AuditEvent::query()->where('action', 'reports.exported')->where('subject_id', $run->id)->sole();
    expect($heavy->after)->toEqual(['report' => FixtureReport::KEY, 'params' => ['count' => 80], 'format' => 'pdf']);

    app(RunReport::class)->handle($run->id);
    $component->call('$refresh')
        ->assertDontSeeHtml('wire:poll')
        ->assertSee(__('ui.export.download'))
        ->assertSeeHtml('wire:click="downloadExport"');
});

it('refuses an export without the report\'s permission', function (): void {
    [$school] = twoSchools();
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    ActsInSchool::signedIn($school, $principal);

    // The screen (fixture.things.view) opens, but shows no Export and refuses one.
    Livewire::test(FixtureExportTable::class)
        ->assertDontSeeHtml('export(')
        ->call('export', 'xlsx')
        ->assertForbidden();
    Livewire::test(FixtureExportTable::class)->set('count', 80)->call('export', 'pdf')->assertForbidden();

    // The Action refuses on its own too, wherever it is called from.
    $report = app(ReportRegistry::class)->get(FixtureReport::KEY);
    expect(fn () => app(ExportReport::class)->now($report, [], ReportFormat::Xlsx))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ExportReport::class)->queue($report, [], ReportFormat::Pdf))->toThrow(AuthorizationException::class);

    expect(AuditEvent::query()->where('action', 'reports.exported')->count())->toBe(0)
        ->and(ReportRun::query()->count())->toBe(0);
});

it('refuses an unknown format', function (): void {
    [$school] = twoSchools();
    ActsInSchool::setupAdmin($school);

    Livewire::test(FixtureExportTable::class)->call('export', 'csv')->assertNotFound();
});

it('locks the run id, so the client cannot point the screen at another run', function (): void {
    [$school] = twoSchools();
    ActsInSchool::setupAdmin($school);

    Livewire::test(FixtureExportTable::class)->set('exportRunId', 'x');
})->throws(CannotUpdateLockedPropertyException::class);

it('refuses params that are not a few short flat values', function (array $params): void {
    [$school] = twoSchools();
    ActsInSchool::setupAdmin($school);
    $report = app(ReportRegistry::class)->get(FixtureReport::KEY);

    expect(fn () => app(ExportReport::class)->now($report, $params, ReportFormat::Xlsx))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(ExportReport::class)->queue($report, $params, ReportFormat::Pdf))->toThrow(InvalidArgumentException::class)
        ->and(AuditEvent::query()->where('action', 'reports.exported')->count())->toBe(0)
        ->and(ReportRun::query()->count())->toBe(0);
})->with([
    'nested' => [['class' => ['a', 'b']]],
    'a float' => [['rate' => 1.5]],
    'long text' => [['search' => str_repeat('a', 101)]],
    'too many keys' => [array_fill_keys(array_map(fn (int $i): string => "k{$i}", range(1, 21)), 1)],
    'a list' => [['a', 'b']],
]);

it('returns the queued run on a second click instead of queuing another', function (): void {
    [$school] = twoSchools();
    ActsInSchool::setupAdmin($school);
    Queue::fake();

    $component = Livewire::test(FixtureExportTable::class)->set('count', 80)->call('export', 'pdf')->call('export', 'pdf');
    $run = ReportRun::query()->sole();
    expect($component->get('exportRunId'))->toBe($run->id);
    Queue::assertPushed(RunReportJob::class, 1);

    // Other params, or another format, are another export.
    $component->call('export', 'xlsx')->set('count', 81)->call('export', 'pdf');
    expect(ReportRun::query()->count())->toBe(3);

    // Once the first is done, the same export again is a new run.
    app(RunReport::class)->handle($run->id);
    Livewire::test(FixtureExportTable::class)->set('count', 80)->call('export', 'pdf');
    expect(ReportRun::query()->count())->toBe(4);
});

it('mints the download link when it is clicked, not when the page renders', function (): void {
    [$school] = twoSchools();
    ActsInSchool::setupAdmin($school);
    Queue::fake();

    Livewire::test(FixtureExportTable::class)->call('downloadExport')->assertNotFound();
    $component = Livewire::test(FixtureExportTable::class)->set('count', 80)->call('export', 'xlsx');

    app(RunReport::class)->handle(ReportRun::query()->sole()->id);
    $component->call('$refresh')->assertSee(__('ui.export.download'))->assertDontSeeHtml('/files/');
    $component->call('downloadExport')->assertRedirectContains('/files/');
});

it('names the download after the title, without path or control characters', function (): void {
    $report = new class extends FixtureReport
    {
        public function title(): string
        {
            return "Fees/Dues\\2026\x07\u{202E}";
        }
    };

    expect(app(ReportOutput::class)->filename($report, ReportFormat::Pdf))->toBe('Fees_Dues_2026.pdf');
});
