<?php

declare(strict_types=1);

use App\Platform\Audit\AuditWriter;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActsInSchool;

it('lets sms_app insert and select audit_events but not update or delete them', function (): void {
    ActsInSchool::as(School::factory()->create());
    $event = app(AuditWriter::class)->record('probe.grants');

    expect(AuditEvent::query()->whereKey($event->id)->exists())->toBeTrue();

    // Each failing statement runs in a savepoint so the test's own transaction survives.
    foreach (['update audit_events set action = ?', 'delete from audit_events where action <> ?'] as $sql) {
        expect(fn () => DB::transaction(fn () => DB::statement($sql, ['tampered'])))
            ->toThrow(QueryException::class, 'permission denied');
    }

    expect(DB::table('audit_events')->where('id', $event->id)->value('action'))->toBe('probe.grants');
});

it('keeps platform_audit_events insert-only for sms_app too', function (): void {
    app(AuditWriter::class)->recordPlatform('platform.probe');

    foreach (['update platform_audit_events set action = ?', 'delete from platform_audit_events where action <> ?'] as $sql) {
        expect(fn () => DB::transaction(fn () => DB::statement($sql, ['tampered'])))
            ->toThrow(QueryException::class, 'permission denied');
    }

    expect(DB::table('platform_audit_events')->value('action'))->toBe('platform.probe');
});

it('grants the app role exactly select and insert on both tables, and truncate on neither', function (string $table): void {
    $has = fn (string $privilege): bool => dbRow('select has_table_privilege(\'sms_app\', ?, ?) as ok', [$table, $privilege])['ok'] === true;

    expect($has('SELECT'))->toBeTrue()->and($has('INSERT'))->toBeTrue()
        ->and($has('UPDATE'))->toBeFalse()->and($has('DELETE'))->toBeFalse()
        ->and($has('TRUNCATE'))->toBeFalse();
})->with(['audit_events', 'platform_audit_events']);

it('has no foreign key pointing at either audit table', function (): void {
    $pointing = dbStrings(
        "select conrelid::regclass::text from pg_constraint where contype = 'f' and confrelid in ('audit_events'::regclass, 'platform_audit_events'::regclass)",
    );

    expect($pointing)->toBe([]);
});

it('stores ip as inet and the extras as jsonb', function (): void {
    $types = dbStrings("select column_name || ':' || data_type from information_schema.columns where table_name = 'audit_events' and column_name in ('ip','before','after','occurred_at') order by 1");

    expect($types)->toBe(['after:jsonb', 'before:jsonb', 'ip:inet', 'occurred_at:timestamp with time zone']);
});
