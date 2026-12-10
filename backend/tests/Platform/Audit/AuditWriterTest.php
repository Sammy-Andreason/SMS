<?php

declare(strict_types=1);

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Audit\AuditVia;
use App\Platform\Audit\AuditWriter;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Audit\Models\PlatformAuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\MissingSchoolContext;
use App\Platform\Tenancy\Models\School;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Fixtures\Jobs\WritesAuditJob;
use Tests\Support\ActsInSchool;

/** The one audit event with that action in the school, read as that school. */
function onlyAuditEvent(School $school, string $action): AuditEvent
{
    return inSchool($school, function () use ($action): AuditEvent {
        $events = AuditEvent::query()->where('action', $action)->get();
        expect($events)->toHaveCount(1);

        return $events->firstOrFail();
    });
}

it('records actor, via, request id and a stable subject type', function (): void {
    $school = School::factory()->create();
    $admin = ActsInSchool::userWithRole($school, Role::SchoolAdmin);
    $staff = inSchool($school, fn (): Staff => Staff::factory()->create());

    Route::middleware(['api', 'auth:sanctum', 'school'])->post('api/v1/schools/{school}/audit-probe', function () use ($staff): array {
        app(AuditWriter::class)->record('probe.ran', $staff, ['a' => 1], ['a' => 2], 'because');

        return ['ok' => true];
    });

    $requestId = (string) Str::uuid();
    Sanctum::actingAs($admin);
    http()->withHeaders(['X-Request-Id' => $requestId])->postJson("/api/v1/schools/{$school->id}/audit-probe")
        ->assertOk()
        ->assertHeader('X-Request-Id', $requestId);

    $event = onlyAuditEvent($school, 'probe.ran');

    expect($event->action)->toBe('probe.ran')
        ->and($event->actor_user_id)->toBe($admin->id)
        ->and($event->actor_role)->toBe('school_admin')
        ->and($event->via)->toBe(AuditVia::Api)
        ->and($event->request_id)->toBe($requestId)
        ->and($event->subject_type)->toBe('people.staff')
        ->and($event->subject_id)->toBe($staff->id)
        ->and($event->before)->toBe(['a' => 1])
        ->and($event->after)->toBe(['a' => 2])
        ->and($event->reason)->toBe('because')
        ->and($event->school_id)->toBe($school->id);
    expect(inSchool($school, fn (): mixed => dbRow('select host(ip) as ip from audit_events where id = ?', [$event->id])['ip'] ?? null))->toBe('127.0.0.1');
});

it('replaces a request id that is not a uuid and generates one when none is sent', function (?string $sent): void {
    Route::middleware('api')->get('api/v1/request-id-probe', fn (): array => ['request_id' => Context::get('request_id')]);

    $headers = $sent === null ? [] : ['X-Request-Id' => $sent];
    $response = http()->withHeaders($headers)->getJson('/api/v1/request-id-probe')->assertOk();
    $json = $response->json('request_id');
    $id = is_string($json) ? $json : '';

    expect(Str::isUuid($id))->toBeTrue()->and($id)->not->toBe($sent);
    $response->assertHeader('X-Request-Id', $id);
})->with(['none' => [null], 'junk' => ['not-a-uuid; drop table'], 'oversized' => [str_repeat('a', 500)]]);

it('marks events made under a support-only role as via=support', function (): void {
    $school = ActsInSchool::as(School::factory()->create());
    $registry = app(PermissionRegistry::class);

    app()->instance(AccessContext::class, new AccessContext((string) Str::uuid7(), [Role::Support], null, [], null, $registry));
    $support = app(AuditWriter::class)->record('probe.support');

    app()->instance(AccessContext::class, new AccessContext((string) Str::uuid7(), [Role::SchoolAdmin, Role::Support], null, [], null, $registry));
    $mixed = app(AuditWriter::class)->record('probe.mixed');

    expect($support->via)->toBe(AuditVia::Support)->and($support->actor_role)->toBe('support')
        ->and($mixed->via)->toBe(AuditVia::Console)->and($mixed->actor_role)->toBe('school_admin')
        ->and($support->school_id)->toBe($school->id);
});

it('writes actor_role staff for a custom-only holder and the built-in key otherwise', function (): void {
    $school = School::factory()->create();
    inSchool($school, function (): void {
        $role = SchoolRole::factory()->create(['name' => 'Website editor']);
        SchoolRolePermission::factory()->create(['role_id' => $role->id, 'permission' => 'people.student.view', 'granted' => true]);
        StaffRole::factory()->forRole($role)->create(['staff_id' => Staff::factory()->create(['email' => 'audit-editor@example.com'])->id]);
    });
    $editor = app(IdentityBinder::class)->onVerified(identifierOf('audit-editor@example.com'));
    $librarian = ActsInSchool::userWithRole($school, Role::Librarian);

    ActsInSchool::signedIn($school, $editor);
    $custom = app(AuditWriter::class)->record('probe.custom');
    ActsInSchool::signedIn($school, $librarian);
    $builtIn = app(AuditWriter::class)->record('probe.built_in');
    ActsInSchool::none();

    expect($custom->actor_role)->toBe('staff')
        ->and($custom->actor_user_id)->toBe($editor->id)
        ->and($builtIn->actor_role)->toBe('librarian');
});

it('writes actor_role staff for a custom-role holder who is also a parent, and parent for a parent alone', function (): void {
    $school = School::factory()->create();
    ActsInSchool::as($school);
    $registry = app(PermissionRegistry::class);

    app()->instance(AccessContext::class, new AccessContext('custom-parent', [Role::Parent], 'staff-1', ['guardian-1'], null, $registry, ['people.student.view'], true));
    $customParent = app(AuditWriter::class)->record('probe.custom_parent');
    app()->instance(AccessContext::class, new AccessContext('librarian-parent', [Role::Librarian, Role::Parent], 'staff-2', ['guardian-2'], null, $registry));
    $librarianParent = app(AuditWriter::class)->record('probe.librarian_parent');
    app()->instance(AccessContext::class, new AccessContext('parent', [Role::Parent], null, ['guardian-3'], null, $registry));
    $parent = app(AuditWriter::class)->record('probe.parent');
    app()->forgetInstance(AccessContext::class);

    expect($customParent->actor_role)->toBe('staff')
        ->and($librarianParent->actor_role)->toBe('librarian')
        ->and($parent->actor_role)->toBe('parent');
});

it('records via=console with no actor, request id or ip outside a request', function (): void {
    ActsInSchool::as(School::factory()->create());

    $event = app(AuditWriter::class)->record('probe.console');

    expect($event->via)->toBe(AuditVia::Console)
        ->and($event->actor_user_id)->toBeNull()
        ->and($event->actor_role)->toBeNull()
        ->and($event->request_id)->toBeNull()
        ->and($event->subject_type)->toBeNull()
        ->and(dbRow('select ip from audit_events where id = ?', [$event->id])['ip'])->toBeNull();
});

it('records via=console when an artisan command writes it', function (): void {
    ActsInSchool::as(School::factory()->create());
    Artisan::registerCommand(new class extends Command
    {
        protected $signature = 'audit:probe';

        public function handle(AuditWriter $writer): void
        {
            $writer->record('probe.command');
        }
    });

    Artisan::call('audit:probe');

    expect(AuditEvent::query()->where('action', 'probe.command')->firstOrFail()->via)->toBe(AuditVia::Console);
});

it('records via=job with the request id carried in Context', function (): void {
    $school = School::factory()->create();
    config(['queue.default' => 'database']);
    $requestId = (string) Str::uuid();

    app(CurrentSchool::class)->set($school);
    Context::add('request_id', $requestId);
    // The dispatching request came in over the API: the job must still say job.
    Context::addHidden('audit.channel', 'api');
    WritesAuditJob::dispatch();
    Context::flush();
    app(CurrentSchool::class)->clear();

    expect(Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1]))->toBe(0);

    $event = onlyAuditEvent($school, 'probe.ran');
    expect($event->via)->toBe(AuditVia::Job)
        ->and($event->request_id)->toBe($requestId)
        ->and($event->actor_user_id)->toBeNull();
});

it('records via=web for a web request', function (): void {
    $school = ActsInSchool::as(School::factory()->create());
    Route::middleware('web')->get('audit-web-probe', function (): string {
        app(AuditWriter::class)->record('probe.web');

        return 'ok';
    });

    http()->get('/audit-web-probe')->assertOk();

    $event = AuditEvent::query()->where('action', 'probe.web')->firstOrFail();
    expect($event->via)->toBe(AuditVia::Web)->and($event->school_id)->toBe($school->id)
        ->and(Str::isUuid((string) $event->request_id))->toBeTrue();
});

it('refuses to write to audit_events with no school set', function (): void {
    app(CurrentSchool::class)->clear();

    expect(fn () => app(AuditWriter::class)->record('probe.nowhere'))->toThrow(MissingSchoolContext::class);
});

it('refuses a subject that belongs to another school', function (): void {
    [$a, $b] = twoSchools();
    $staff = inSchool($b, fn (): Staff => Staff::factory()->create());
    ActsInSchool::as($a);

    expect(fn () => app(AuditWriter::class)->record('probe.cross', $staff))->toThrow(LogicException::class);
});

it('writes owner actions to platform_audit_events, with or without a school', function (): void {
    $school = School::factory()->create();
    app(CurrentSchool::class)->clear();

    $event = app(AuditWriter::class)->recordPlatform('platform.school.created', $school->id, null, null, ['name' => 'X'], 'onboarding');
    $bare = app(AuditWriter::class)->recordPlatform('platform.noop');

    expect($event)->toBeInstanceOf(PlatformAuditEvent::class)
        ->and($event->school_id_ref)->toBe($school->id)
        ->and($event->via)->toBe(AuditVia::Console)
        ->and($event->after)->toBe(['name' => 'X'])
        ->and($bare->school_id_ref)->toBeNull()
        ->and(DB::table('platform_audit_events')->count())->toBe(2);
});
