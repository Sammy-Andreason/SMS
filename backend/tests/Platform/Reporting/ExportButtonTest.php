<?php

declare(strict_types=1);

use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Reporting\Actions\ExportReport;
use App\Platform\Reporting\Actions\RunReport;
use App\Platform\Reporting\Models\ReportRun;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Reporting\ReportStatus;
use Illuminate\Auth\Access\AuthorizationException;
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
    $component->assertSeeHtml('wire:poll')->assertSee(__('ui.export.preparing'));

    $heavy = AuditEvent::query()->where('action', 'reports.exported')->where('subject_id', $run->id)->sole();
    expect($heavy->after)->toEqual(['report' => FixtureReport::KEY, 'params' => ['count' => 80], 'format' => 'pdf']);

    app(RunReport::class)->handle($run->id);
    $component->call('$refresh')
        ->assertDontSeeHtml('wire:poll')
        ->assertSee(__('ui.export.download'))
        ->assertSeeHtml('/files/');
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
