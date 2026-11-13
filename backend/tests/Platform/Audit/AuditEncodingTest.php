<?php

declare(strict_types=1);

use App\Modules\People\Actions\ArchiveStaff;
use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Models\Staff;
use App\Platform\Audit\AuditVia;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Fixtures\Jobs\WritesAuditJob;
use Tests\Fixtures\Models\FixtureAudited;
use Tests\Fixtures\Models\FixtureAuditedSecret;
use Tests\Support\ActsInSchool;

beforeEach(function (): void {
    Relation::morphMap([FixtureAudited::ALIAS => FixtureAudited::class, 'fixture.audited_secret' => FixtureAuditedSecret::class]);
});

/**
 * A subject's audit events, oldest first.
 *
 * @return list<AuditEvent>
 */
function auditTrail(string $subjectId): array
{
    return array_values(AuditEvent::query()->where('subject_id', $subjectId)->orderBy('occurred_at')->orderBy('id')->get()->all());
}

// Audit rows are permanent, so how a value is written must not depend on which side of the change it is on.
it('writes before and after in the same form for dates and timestamps', function (): void {
    app(CurrentSchool::class)->set(School::factory()->create());
    $staff = Staff::factory()->create(['joined_on' => '2026-02-01']);
    $staff->update(['joined_on' => '2026-03-15']);
    $staff->update(['archived_at' => '2026-11-14 01:00:00+00']);
    $staff->update(['archived_at' => '2026-11-15 02:30:00+00']);

    $events = auditTrail($staff->id);

    expect($events[0]->after['joined_on'] ?? null)->toBe('2026-02-01T00:00:00.000000Z');
    expect($events[1]->before)->toBe(['joined_on' => '2026-02-01T00:00:00.000000Z'])
        ->and($events[1]->after)->toBe(['joined_on' => '2026-03-15T00:00:00.000000Z']);
    expect($events[2]->action)->toBe('people.staff.archived')
        ->and($events[2]->before)->toBe(['archived_at' => null])
        ->and($events[2]->after)->toBe(['archived_at' => '2026-11-14T01:00:00.000000Z']);
    // The raw database value on one side and the cast value on the other used to differ here.
    expect($events[3]->before)->toBe(['archived_at' => '2026-11-14T01:00:00.000000Z'])
        ->and($events[3]->after)->toBe(['archived_at' => '2026-11-15T02:30:00.000000Z']);
});

it('redacts the attributes a model names in auditRedact(), in every event', function (): void {
    app(CurrentSchool::class)->set(School::factory()->create());
    $thing = FixtureAuditedSecret::query()->create(['name' => 'bank 111', 'status' => 'open']);
    $thing->update(['name' => 'bank 222', 'status' => 'closed']);
    $thing->delete();

    $events = auditTrail($thing->id);

    expect($events)->toHaveCount(3);
    expect($events[0]->after['name'] ?? null)->toBe('[redacted]');
    expect($events[1]->before)->toBe(['name' => '[redacted]', 'status' => 'open'])
        ->and($events[1]->after)->toBe(['name' => '[redacted]', 'status' => 'closed']);
    expect($events[2]->before['name'] ?? null)->toBe('[redacted]');
    expect(json_encode(array_map(fn (AuditEvent $event): array => [$event->before, $event->after], $events)))->not->toContain('bank ');

    // The control: the same table through the model that redacts nothing extra.
    $plain = FixtureAudited::factory()->create(['name' => 'visible']);
    expect(AuditEvent::query()->where('subject_id', $plain->id)->sole()->after['name'] ?? null)->toBe('visible');
});

it('writes exactly one archived event, and no updated event, when ArchiveStaff archives', function (): void {
    [$a] = twoSchools();
    app(CurrentSchool::class)->set($a);
    app(SaveStaff::class)->handle(['name' => 'Admin', 'roles' => [Role::SchoolAdmin]]);
    $staff = app(SaveStaff::class)->handle(['name' => 'Pema', 'roles' => [Role::Facilitator]]);

    app(ArchiveStaff::class)->handle($staff);
    // Archiving again keeps the first date and writes nothing.
    app(ArchiveStaff::class)->handle($staff);

    $actions = AuditEvent::query()->where('subject_id', $staff->id)->orderBy('occurred_at')->orderBy('id')->pluck('action')->all();

    expect($actions)->toBe(['people.staff.created', 'people.staff.archived']);
});

it('names the user who started a job as the actor of what the job writes', function (): void {
    config(['queue.default' => 'database']);
    Route::middleware(['api', 'auth:sanctum', 'school'])->post('api/v1/schools/{school}/start-job', function (): array {
        WritesAuditJob::dispatch();

        return ['queued' => true];
    });
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $token = $user->createToken((string) Str::uuid())->plainTextToken;

    http()->withToken($token)->postJson("/api/v1/schools/{$a->id}/start-job")->assertOk();
    // The worker is another process: nobody is signed in there.
    app('auth')->forgetGuards();

    expect(Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1]))->toBe(0);

    $event = inSchool($a, fn (): AuditEvent => AuditEvent::query()->where('action', 'probe.ran')->sole());
    expect($event->via)->toBe(AuditVia::Job)
        ->and($event->actor_user_id)->toBe($user->id)
        // The role is the request's, and a job has no request.
        ->and($event->actor_role)->toBeNull();
});
