<?php

declare(strict_types=1);

use App\Platform\Http\DryRunCheck;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\TestDatabaseName;

/*
 * The pilot dry run's tooling (C16 review I1): bin/dryrun-db.sh makes and drops only a database named sms_dryrun_…
 * (never sms, never sms_test, before it runs anything), .env.dryrun.example sets the dry run's environment once
 * (APP_ENV=dryrun loads .env.dryrun), the dry run's files have their own root, and a served app in the dry-run
 * environment says which database it is on, so the owner checks it before entering a real receipt.
 */

it('refuses any database name that is not a dry run\'s, before it touches the database', function (string $name): void {
    // An empty PATH: if the script reached psql, it could not run it, and the message would differ.
    $result = Process::path(base_path())->env(['PATH' => '/usr/bin:/bin', 'PGHOST' => '/nonexistent'])->run(['bin/dryrun-db.sh', $name]);
    $dropped = Process::path(base_path())->env(['PATH' => '/usr/bin:/bin', 'PGHOST' => '/nonexistent'])->run(['bin/dryrun-db.sh', $name, '--drop']);

    expect($result->exitCode())->toBe(2)
        ->and($result->errorOutput())->toContain('only a database named sms_dryrun_')
        ->and($dropped->exitCode())->toBe(2)
        ->and($dropped->errorOutput())->toContain('only a database named sms_dryrun_');
})->with(['sms', 'sms_test', 'sms_dryrun_', 'sms_dryrun_x;drop', 'other', '']);

it('sets the dry run\'s environment in one file: its own database, cookie, port, files and no sending', function (): void {
    $example = (string) file_get_contents(base_path('.env.dryrun.example'));

    expect($example)->toContain('APP_ENV=dryrun', 'DB_DATABASE=sms_dryrun_', 'QUEUE_CONNECTION=sync', 'SMS_DRIVER=log', 'MAIL_MAILER=log', 'SESSION_COOKIE=sms_dryrun_session', 'PRIVATE_FILES_ROOT=')
        ->and((string) file_get_contents(base_path('.gitignore')))->toContain('.env.dryrun');
});

it('keeps the private files where PRIVATE_FILES_ROOT says, the dev storage otherwise', function (): void {
    expect(config('filesystems.disks.local.root'))->toBe(storage_path('app/private'))
        ->and(config('filesystems.disks.files.root'))->toBe(storage_path('app/private'));

    putenv('PRIVATE_FILES_ROOT=/tmp/dryrun-files');
    $_ENV['PRIVATE_FILES_ROOT'] = $_SERVER['PRIVATE_FILES_ROOT'] = '/tmp/dryrun-files';
    try {
        $config = require base_path('config/filesystems.php');
    } finally {
        putenv('PRIVATE_FILES_ROOT');
        unset($_ENV['PRIVATE_FILES_ROOT'], $_SERVER['PRIVATE_FILES_ROOT']);
    }

    /** @var array{disks: array<string, array{root?: string}>} $config */
    expect($config['disks']['local']['root'] ?? null)->toBe('/tmp/dryrun-files')
        ->and($config['disks']['files']['root'] ?? null)->toBe('/tmp/dryrun-files');
});

it('says which database the served app is on, in the dry-run environment only', function (): void {
    expect(fn () => app(DryRunCheck::class)())->toThrow(NotFoundHttpException::class);

    app()->instance('env', 'dryrun');
    $response = app(DryRunCheck::class)();

    expect($response->getStatusCode())->toBe(200)
        // The test database, or a parallel worker's clone of it (<name>_<n>): the server's own name for the connection's database.
        ->and((string) $response->getContent())->toBe('Dry run: this app is on the database '.DB::connection()->getDatabaseName().'.')
        ->and((string) $response->getContent())->toStartWith('Dry run: this app is on the database '.TestDatabaseName::resolve());
});

it('refuses to boot in the dry-run environment unless both connections are on a dry run\'s database (C16 fix round 2, R-M2)', function (): void {
    // The console as the runbook runs it: .env's database (sms) left as copied, or the owner connection's alone.
    $artisan = fn (array $env): ProcessResult => Process::path(base_path())->env($env)->run([PHP_BINARY, 'artisan', '--version']);

    $copied = $artisan(['APP_ENV' => 'dryrun', 'DB_DATABASE' => 'sms']);
    expect($copied->exitCode())->not->toBe(0)
        ->and($copied->output().$copied->errorOutput())->toContain('only on a database named sms_dryrun_');
    expect($artisan(['APP_ENV' => 'dryrun', 'DB_DATABASE' => 'sms_dryrun_check'])->exitCode())->toBe(0)
        // Any other environment is left alone.
        ->and($artisan(['APP_ENV' => 'local', 'DB_DATABASE' => 'sms'])->exitCode())->toBe(0);
});
