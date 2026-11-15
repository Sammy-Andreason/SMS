<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
use App\Platform\Files\FileStore;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Reporting\Actions\ExportReport;
use App\Platform\Reporting\Actions\RunReport;
use App\Platform\Reporting\Jobs\RunReportJob;
use App\Platform\Reporting\Models\ReportRun;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Reporting\ReportStatus;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\Queues;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Smalot\PdfParser\Parser;
use Tests\Fixtures\Reports\FixtureReport;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;

beforeEach(function (): void {
    Fixtures::enable();
});

afterEach(function (): void {
    ActsInSchool::none();
});

/** A school admin of a new school, signed in, who queues a run of the fixture report. */
function queuedRun(ReportFormat $format, int $count = 5): ReportRun
{
    [$school] = twoSchools();
    $user = ActsInSchool::userWithRole($school, Role::SchoolAdmin);
    $user->forceFill(['display_name' => 'Sonam Tobgay'])->save();
    ActsInSchool::signedIn($school, $user);

    return app(ExportReport::class)->queue(app(ReportRegistry::class)->get(FixtureReport::KEY), ['count' => $count], $format);
}

it('a heavy report runs as a job and stores a file', function (): void {
    config(['queue.default' => 'database']);
    $run = queuedRun(ReportFormat::Pdf);
    $school = app(CurrentSchool::class)->require();

    expect($run->status)->toBe(ReportStatus::Queued)
        ->and($run->report_key)->toBe(FixtureReport::KEY)
        ->and($run->params)->toBe(['count' => 5])
        ->and($run->format)->toBe(ReportFormat::Pdf)
        ->and($run->file_id)->toBeNull()
        ->and(DB::table('jobs')->where('queue', Queues::REPORTS)->count())->toBe(1);

    // A worker starts with no school and nobody signed in.
    app(CurrentSchool::class)->clear();
    expect(Artisan::call('queue:work', ['connection' => Queues::REPORTS_CONNECTION, '--queue' => Queues::REPORTS, '--once' => true, '--tries' => 1]))->toBe(0);

    ActsInSchool::as($school);
    $run->refresh();
    expect($run->status)->toBe(ReportStatus::Done)
        ->and($run->finished_at)->not->toBeNull()
        ->and($run->error)->toBeNull()
        ->and($run->file_id)->toBeString();

    $file = StoredFile::query()->findOrFail($run->file_id);
    $bytes = app(FileStore::class)->contents($file);
    expect($file->mime)->toBe('application/pdf')
        ->and($file->original_name)->toEndWith('.pdf')
        ->and($file->path)->toContain('/reports/');
    // Printed by whoever asked for it, though nobody is signed in to the worker.
    expect((new Parser)->parseContent($bytes)->getText())->toContain('Sonam Tobgay')->toContain('Student 5');
});

it('stores an Excel run as an xlsx file', function (): void {
    $run = queuedRun(ReportFormat::Xlsx);

    app(RunReport::class)->handle($run->id);

    $file = StoredFile::query()->findOrFail($run->refresh()->file_id);
    expect($file->mime)->toBe(ReportFormat::Xlsx->mime())
        ->and($file->original_name)->toEndWith('.xlsx')
        ->and(app(FileStore::class)->contents($file))->toStartWith('PK');
});

it('running the job twice stores one file', function (): void {
    Queue::fake();
    $run = queuedRun(ReportFormat::Xlsx);
    Queue::assertPushedOn(Queues::REPORTS, RunReportJob::class, fn (RunReportJob $job): bool => $job->runId === $run->id);

    $job = new RunReportJob($run->id);
    $job->handle(app(RunReport::class));
    $fileId = $run->refresh()->file_id;
    $job->handle(app(RunReport::class));

    expect($run->refresh()->file_id)->toBe($fileId)
        ->and($run->status)->toBe(ReportStatus::Done)
        ->and(StoredFile::query()->count())->toBe(1);
});

it('records a run that fails, and runs it no more', function (): void {
    $run = queuedRun(ReportFormat::Xlsx, count: -1);

    app(RunReport::class)->handle($run->id);

    $run->refresh();
    expect($run->status)->toBe(ReportStatus::Failed)
        ->and($run->error)->toBe(RuntimeException::class)
        ->and($run->finished_at)->not->toBeNull()
        ->and(StoredFile::query()->count())->toBe(0);

    app(RunReport::class)->handle($run->id);
    expect($run->refresh()->status)->toBe(ReportStatus::Failed);
});

it('freezes a run but for its status, and sets its file once', function (): void {
    $run = queuedRun(ReportFormat::Xlsx);
    app(RunReport::class)->handle($run->id);
    $other = StoredFile::factory()->create();

    expect(fn () => DB::transaction(fn () => DB::table('report_runs')->where('id', $run->id)->update(['file_id' => $other->id])))
        ->toThrow(QueryException::class, 'can be set once only');
    expect(fn () => DB::transaction(fn () => DB::table('report_runs')->where('id', $run->id)->update(['report_key' => 'fixture.other'])))
        ->toThrow(QueryException::class, 'cannot change');
    expect(fn () => DB::transaction(fn () => DB::table('report_runs')->where('id', $run->id)->delete()))
        ->toThrow(QueryException::class);
});

it('fails a run left running by a dead job, and leaves a finished one alone', function (): void {
    $stuck = queuedRun(ReportFormat::Xlsx);
    $job = new RunReportJob($stuck->id);
    expect($job->timeout)->toBeLessThan(config()->integer('queue.connections.'.Queues::REPORTS_CONNECTION.'.retry_after'))
        ->and($job->failOnTimeout)->toBeTrue();
    $school = app(CurrentSchool::class)->require();
    DB::table('report_runs')->where('id', $stuck->id)->update(['status' => ReportStatus::Running->value]);
    $done = app(ExportReport::class)->queue(app(ReportRegistry::class)->get(FixtureReport::KEY), ['count' => 1], ReportFormat::Xlsx);
    app(RunReport::class)->handle($done->id);
    $doneFile = $done->refresh()->file_id;

    $doneJob = new RunReportJob($done->id);

    // The worker calls failed() outside the job's middleware: no school is current.
    ActsInSchool::none();
    $job->failed(new TimeoutExceededException('timed out'));
    $doneJob->failed(new RuntimeException('late'));

    ActsInSchool::as($school);
    expect($stuck->refresh()->status)->toBe(ReportStatus::Failed)
        ->and($stuck->error)->toBe(TimeoutExceededException::class)
        ->and($stuck->finished_at)->not->toBeNull()
        ->and($done->refresh()->status)->toBe(ReportStatus::Done)
        ->and($done->file_id)->toBe($doneFile)
        ->and($done->error)->toBeNull();
});

it('fails a run whose requester no longer holds the report\'s permission', function (): void {
    [$school] = twoSchools();
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    ActsInSchool::as($school);
    $run = ReportRun::factory()->create(['report_key' => FixtureReport::KEY, 'params' => ['count' => 2], 'requested_by_user_id' => $principal->id]);

    app(RunReport::class)->handle($run->id);

    expect($run->refresh()->status)->toBe(ReportStatus::Failed)
        ->and($run->error)->toBe(AuthorizationException::class)
        ->and(StoredFile::query()->count())->toBe(0);
});

it('leaves a run abandoned under its worker failed, and the worker finishes quietly', function (): void {
    $run = queuedRun(ReportFormat::Xlsx, count: FixtureReport::ABANDONED_WHILE_RUNNING);

    app(RunReport::class)->handle($run->id);

    expect($run->refresh()->status)->toBe(ReportStatus::Failed)
        ->and($run->error)->toBe(RuntimeException::class)
        ->and($run->file_id)->toBeNull()
        ->and(StoredFile::query()->count())->toBe(0);
});

it('runs heavy reports on their own connection, with time for a long one', function (): void {
    $run = queuedRun(ReportFormat::Xlsx);
    $job = new RunReportJob($run->id);
    $retryAfter = config()->integer('queue.connections.'.Queues::REPORTS_CONNECTION.'.retry_after');

    expect($job->connection)->toBe(Queues::REPORTS_CONNECTION)
        ->and($job->queue)->toBe(Queues::REPORTS)
        ->and(config('queue.connections.'.Queues::REPORTS_CONNECTION.'.driver'))->toBe('database')
        ->and($retryAfter)->toBe(600)
        ->and($job->timeout)->toBe(540)
        ->and($job->timeout)->toBeLessThan($retryAfter)
        ->and($job->failOnTimeout)->toBeTrue()
        // The main worker never takes a report: it would reserve one for its own 90 s only.
        ->and(explode(',', Queues::WORKER_LIST))->not->toContain(Queues::REPORTS);
});
