<?php

declare(strict_types=1);

use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\MissingSchoolContext;
use App\Platform\Tenancy\SchoolSwitchInTransaction;
use Illuminate\Support\Facades\DB;

it('sets app.school_id on the connection and clears it', function (): void {
    $current = app(CurrentSchool::class);
    [$a] = twoSchools();

    $current->set($a);

    expect(dbSchoolSetting())->toBe($a->id)
        ->and($current->id())->toBe($a->id)
        ->and($current->get()?->is($a))->toBeTrue()
        ->and($current->require()->is($a))->toBeTrue();

    $current->clear();

    expect(dbSchoolSetting())->toBe('')
        ->and($current->id())->toBeNull()
        ->and($current->get())->toBeNull();
});

it('throws MissingSchoolContext from require() when no school is set', function (): void {
    expect(fn () => app(CurrentSchool::class)->require())->toThrow(MissingSchoolContext::class);
});

it('restores the previous school after run(), also when the callback throws', function (): void {
    $current = app(CurrentSchool::class);
    [$a, $b] = twoSchools();
    $current->set($a);

    $result = $current->run($b, fn (): string => dbSchoolSetting());

    expect($result)->toBe($b->id)
        ->and(dbSchoolSetting())->toBe($a->id)
        ->and($current->id())->toBe($a->id);

    expect(fn () => $current->run($b, function (): never {
        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class, 'boom');

    expect(dbSchoolSetting())->toBe($a->id)
        ->and($current->id())->toBe($a->id);
});

it('clears again after run() when no school was set before', function (): void {
    $current = app(CurrentSchool::class);
    [$a] = twoSchools();

    expect(fn () => $current->run($a, function (): never {
        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class);

    expect(dbSchoolSetting())->toBe('')
        ->and($current->id())->toBeNull();
});

it('refuses to set or clear a school inside an open transaction', function (): void {
    $current = app(CurrentSchool::class);
    [$a, $b] = twoSchools();
    $current->set($a);

    expect(fn () => DB::transaction(fn () => $current->set($b)))
        ->toThrow(SchoolSwitchInTransaction::class);
    expect(fn () => DB::transaction(fn () => $current->clear()))
        ->toThrow(SchoolSwitchInTransaction::class);

    expect(dbSchoolSetting())->toBe($a->id)
        ->and($current->id())->toBe($a->id);
});

it('refuses run() inside an open transaction', function (): void {
    $current = app(CurrentSchool::class);
    [, $b] = twoSchools();
    $called = false;

    expect(fn () => DB::transaction(fn () => $current->run($b, function () use (&$called): void {
        $called = true;
    })))->toThrow(SchoolSwitchInTransaction::class);

    expect($called)->toBeFalse()
        ->and(dbSchoolSetting())->toBe('');
});

it('re-applies the school after a reconnect', function (): void {
    $current = app(CurrentSchool::class);
    [$a] = twoSchools();

    // DB::reconnect() on the default connection would kill the test wrapper's transaction,
    // so make a second, separately named connection the default for the duration of the test.
    $original = DB::getDefaultConnection();
    config(['database.connections.pgsql_reconnect' => config("database.connections.{$original}")]);
    DB::setDefaultConnection('pgsql_reconnect');

    try {
        $current->set($a);
        $before = DB::scalar('select pg_backend_pid()');

        DB::reconnect();

        // A different backend process is a fresh session that never ran set_config itself.
        expect(DB::scalar('select pg_backend_pid()'))->not->toBe($before)
            ->and(dbSchoolSetting())->toBe($a->id);
    } finally {
        DB::purge('pgsql_reconnect');
        DB::setDefaultConnection($original);
        config(['database.connections.pgsql_reconnect' => null]);
    }
});

it('leaves a fresh session untouched when no school is set', function (): void {
    $original = DB::getDefaultConnection();
    config(['database.connections.pgsql_reconnect' => config("database.connections.{$original}")]);
    DB::setDefaultConnection('pgsql_reconnect');

    try {
        DB::reconnect();

        expect(dbSchoolSetting())->toBe('');
    } finally {
        DB::purge('pgsql_reconnect');
        DB::setDefaultConnection($original);
        config(['database.connections.pgsql_reconnect' => null]);
    }
});
