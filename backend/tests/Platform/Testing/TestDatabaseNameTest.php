<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Support\TestDatabaseName;

// A second worktree runs the suite on its own database (TEST_DB_NAME=sms_test_<letters>), never the dev or demo one.

// The run's own TEST_DB_NAME, put back after each test that changes it.
$saved = getenv('TEST_DB_NAME');

afterEach(function () use ($saved): void {
    putenv(is_string($saved) ? "TEST_DB_NAME={$saved}" : 'TEST_DB_NAME');
});

it('resolves sms_test when TEST_DB_NAME is unset or empty', function (): void {
    putenv('TEST_DB_NAME');
    expect(TestDatabaseName::resolve())->toBe('sms_test');

    putenv('TEST_DB_NAME=');
    expect(TestDatabaseName::resolve())->toBe('sms_test')
        ->and(TestDatabaseName::DEFAULT)->toBe('sms_test');
});

it('accepts sms_test_b and sms_test_wt', function (string $name): void {
    putenv("TEST_DB_NAME={$name}");

    expect(TestDatabaseName::resolve())->toBe($name);
})->with(['sms_test_b', 'sms_test_wt']);

it('refuses the dev and demo databases and clone-shaped names', function (string $name): void {
    putenv("TEST_DB_NAME={$name}");

    expect(fn () => TestDatabaseName::resolve())
        ->toThrow(RuntimeException::class, 'Refusing to run: TEST_DB_NAME must be sms_test or sms_test_<letters>.');
})->with(['sms', 'sms_demo', 'sms_test_2', 'sms_test_b_1', 'SMS_TEST', 'sms_test_', 'sms_test;drop', "sms_test_b\n"]);

it('scopes the sessions check to the name and its numbered clones', function (): void {
    expect(TestDatabaseName::sessionsRegex('sms_test'))->toBe('^sms_test(_[0-9]+)?$')
        ->and(TestDatabaseName::sessionsRegex('sms_test_b'))->toBe('^sms_test_b(_[0-9]+)?$');

    $matches = fn (string $name, string $database): bool => preg_match('/'.TestDatabaseName::sessionsRegex($name).'/', $database) === 1;

    expect($matches('sms_test', 'sms_test'))->toBeTrue()
        ->and($matches('sms_test', 'sms_test_3'))->toBeTrue()
        ->and($matches('sms_test', 'sms_test_b'))->toBeFalse()
        ->and($matches('sms_test', 'sms_test_b_1'))->toBeFalse()
        ->and($matches('sms_test', 'sms'))->toBeFalse()
        ->and($matches('sms_test_b', 'sms_test_b'))->toBeTrue()
        ->and($matches('sms_test_b', 'sms_test_b_12'))->toBeTrue()
        ->and($matches('sms_test_b', 'sms_test'))->toBeFalse()
        ->and($matches('sms_test_b', 'sms_test_1'))->toBeFalse();
});

it('applies the name to DB_DATABASE in every place the env is read', function (): void {
    $saved = [getenv('DB_DATABASE'), $_ENV['DB_DATABASE'] ?? null, $_SERVER['DB_DATABASE'] ?? null];

    try {
        TestDatabaseName::apply('sms_test_wt');

        expect(getenv('DB_DATABASE'))->toBe('sms_test_wt')
            ->and($_ENV['DB_DATABASE'] ?? null)->toBe('sms_test_wt')
            ->and($_SERVER['DB_DATABASE'] ?? null)->toBe('sms_test_wt');
    } finally {
        putenv(is_string($saved[0]) ? "DB_DATABASE={$saved[0]}" : 'DB_DATABASE');
        $_ENV['DB_DATABASE'] = $saved[1];
        $_SERVER['DB_DATABASE'] = $saved[2];
    }
});

it('runs this suite on the resolved database', function (): void {
    // sms_test (or sms_test_<letters>), or a parallel worker's clone of it with _<n> appended.
    expect(DB::scalar('select current_database()'))->toBeString()
        ->toMatch('/'.TestDatabaseName::sessionsRegex(TestDatabaseName::resolve()).'/');
});
