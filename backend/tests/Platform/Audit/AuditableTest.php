<?php

declare(strict_types=1);

use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Platform\Audit\AuditWriter;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\Models\FixtureAudited;
use Tests\Support\ActsInSchool;

beforeEach(function (): void {
    Relation::morphMap([FixtureAudited::ALIAS => FixtureAudited::class]);
    ActsInSchool::as(School::factory()->create());
});

/**
 * The audit events for a subject, oldest first.
 *
 * @return list<AuditEvent>
 */
function eventsFor(FixtureAudited|Staff|StaffRole|Student $subject): array
{
    return array_values(AuditEvent::query()->where('subject_id', $subject->getKey())->orderBy('occurred_at')->orderBy('id')->get()->all());
}

it('writes created, updated (diff only) and archived events', function (): void {
    $thing = FixtureAudited::factory()->create(['name' => 'Alpha']);
    $thing->update(['name' => 'Beta']);
    $thing->update(['archived_at' => '2026-11-14 01:00:00+00']);

    [$created, $updated, $archived] = eventsFor($thing);

    expect($created->action)->toBe('fixture.audited.created')
        ->and($created->before)->toBeNull()
        ->and($created->after)->toMatchArray(['name' => 'Alpha', 'status' => 'open'])
        ->and($created->subject_type)->toBe('fixture.audited');

    // Only what changed; updated_at is never in the diff.
    expect($updated->action)->toBe('fixture.audited.updated')
        ->and($updated->before)->toBe(['name' => 'Alpha'])
        ->and($updated->after)->toBe(['name' => 'Beta']);

    // An archive is one .archived event (not also .updated), carrying the diff.
    expect($archived->action)->toBe('fixture.audited.archived')
        ->and($archived->before)->toBe(['archived_at' => null])
        ->and($archived->after)->toHaveKey('archived_at');
    expect(eventsFor($thing))->toHaveCount(3);
});

it('writes archived when status changes to the model archived value', function (): void {
    $thing = FixtureAudited::factory()->create();
    $thing->update(['status' => 'closed']);
    $thing->update(['status' => 'open']);

    $actions = array_map(fn (AuditEvent $event): string => $event->action, eventsFor($thing));

    expect($actions)->toBe(['fixture.audited.created', 'fixture.audited.archived', 'fixture.audited.updated']);
});

it('names the event after a status the model gives a verb, carrying the diff and the reason', function (): void {
    $thing = FixtureAudited::factory()->create();
    $thing->update(['status' => 'held']);
    $thing->withAuditReason('Checked again')->update(['status' => 'released']);
    $thing->update(['name' => 'Renamed']);

    $events = eventsFor($thing);
    expect(array_map(fn (AuditEvent $event): string => $event->action, $events))
        ->toBe(['fixture.audited.created', 'fixture.audited.held', 'fixture.audited.released', 'fixture.audited.updated'])
        ->and($events[1]->before)->toBe(['status' => 'open'])
        ->and($events[1]->after)->toBe(['status' => 'held'])
        ->and($events[2]->reason)->toBe('Checked again');
});

it('audits a student leaving as archived', function (): void {
    $student = Student::factory()->create();
    $student->update(['status' => StudentStatus::Left]);

    $archived = eventsFor($student)[1];

    expect($archived->action)->toBe('people.student.archived')
        ->and($archived->before)->toBe(['status' => 'active'])
        ->and($archived->after)->toBe(['status' => 'left']);
});

it('writes nothing for a save that changes nothing or only updated_at', function (): void {
    $thing = FixtureAudited::factory()->create();

    $thing->save();
    $thing->touch();

    expect(eventsFor($thing))->toHaveCount(1);
});

it('writes a deleted event carrying the row before it went', function (): void {
    $thing = FixtureAudited::factory()->create(['name' => 'Gone']);
    $id = $thing->id;
    $thing->delete();

    $events = AuditEvent::query()->where('subject_id', $id)->orderBy('occurred_at')->orderBy('id')->get();

    $last = $events->last() ?? throw new LogicException('No events.');

    expect($last->action)->toBe('fixture.audited.deleted')
        ->and($last->before)->toMatchArray(['name' => 'Gone'])
        ->and($last->after)->toBeNull();
});

it('redacts cid in before and after', function (): void {
    $thing = FixtureAudited::factory()->create(['cid' => '11001000123', 'cid_encrypted' => 'enc', 'cid_hash' => 'hash']);
    $thing->update(['cid' => '11001000999', 'cid_encrypted' => 'enc2', 'cid_hash' => 'hash2']);
    $thing->delete();

    [$created, $updated, $deleted] = eventsFor($thing);

    expect($created->after)->toMatchArray(['cid' => '[redacted]', 'cid_encrypted' => '[redacted]', 'cid_hash' => '[redacted]'])
        ->and($updated->before)->toEqual(['cid' => '[redacted]', 'cid_encrypted' => '[redacted]', 'cid_hash' => '[redacted]'])
        ->and($updated->after)->toEqual(['cid' => '[redacted]', 'cid_encrypted' => '[redacted]', 'cid_hash' => '[redacted]'])
        ->and($deleted->before)->toMatchArray(['cid' => '[redacted]']);
    expect(DB::table('audit_events')->where('before', 'like', '%11001000%')->orWhere('after', 'like', '%11001000%')->count())->toBe(0);
});

it('leaves no audit row when the surrounding transaction rolls back', function (): void {
    $before = AuditEvent::query()->count();

    try {
        DB::transaction(function (): void {
            FixtureAudited::factory()->create();
            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
        // expected
    }

    expect(AuditEvent::query()->count())->toBe($before);
});

it('rolls the model change back when its audit row cannot be written, even outside a transaction', function (): void {
    app()->bind(AuditWriter::class, fn (): AuditWriter => new class extends AuditWriter
    {
        public function record(string $action, ?Model $subject = null, ?array $before = null, ?array $after = null, ?string $reason = null): AuditEvent
        {
            throw new RuntimeException('audit unavailable');
        }
    });

    expect(fn () => FixtureAudited::factory()->create())->toThrow(RuntimeException::class, 'audit unavailable');
    expect(FixtureAudited::query()->count())->toBe(0);
});

it('audits staff and role changes, including a role removed by SaveStaff', function (): void {
    $staff = app(SaveStaff::class)->handle(['name' => 'Pema', 'email' => Str::lower((string) Str::ulid()).'@example.com', 'roles' => [Role::Facilitator, Role::Librarian]]);
    app(SaveStaff::class)->handle(['roles' => [Role::Facilitator]], $staff);

    $removed = AuditEvent::query()->where('action', 'people.staff_role.deleted')->get();
    $created = AuditEvent::query()->where('action', 'people.staff_role.created')->count();

    $gone = $removed->first() ?? throw new LogicException('No role.deleted event.');

    expect($created)->toBe(2)
        ->and($removed)->toHaveCount(1)
        ->and($gone->subject_type)->toBe('people.staff_role')
        ->and($gone->before)->toMatchArray(['role' => 'librarian', 'staff_id' => $staff->id])
        ->and(AuditEvent::query()->where('action', 'people.staff.created')->count())->toBe(1);
});

it('names a guardian by its morph alias, and writes nothing more when a save changes nothing', function (): void {
    $guardian = Guardian::factory()->create();
    $guardian->save();
    $guardian->update(['name' => $guardian->name]);

    expect(AuditEvent::query()->where('subject_id', $guardian->id)->pluck('action')->all())->toBe(['people.guardian.created']);
    expect(AuditEvent::query()->where('subject_id', $guardian->id)->value('subject_type'))->toBe('people.guardian');
});

it('writes a reason given with withAuditReason on that write\'s event only, then forgets it', function (): void {
    $thing = FixtureAudited::factory()->create(['name' => 'Alpha']);

    $thing->archived_at = '2026-11-14 01:00:00+00';
    $thing->withAuditReason('  Closed by the office  ')->save();
    // The next write has no reason, and neither does a write that changed nothing.
    $thing->withAuditReason('ignored: nothing changes')->save();
    $thing->update(['name' => 'Beta']);
    $other = FixtureAudited::factory()->create();

    expect(array_map(fn (AuditEvent $event): array => [$event->action, $event->reason], eventsFor($thing)))->toBe([
        ['fixture.audited.created', null],
        ['fixture.audited.archived', 'Closed by the office'],
        ['fixture.audited.updated', null],
    ])->and(eventsFor($other)[0]->reason)->toBeNull();
});

it('writes restored, not updated, when archived_at is cleared, with the reason', function (): void {
    $thing = FixtureAudited::factory()->create(['name' => 'Alpha']);
    $thing->update(['archived_at' => now()]);
    $thing->archived_at = null;
    $thing->withAuditReason('Archived by mistake')->save();

    $events = eventsFor($thing);
    $restored = $events[2];

    // Archive has its own verb; so has its undo (owner decision O17). One event, carrying the diff.
    expect(array_map(fn (AuditEvent $event): string => $event->action, $events))
        ->toBe(['fixture.audited.created', 'fixture.audited.archived', 'fixture.audited.restored'])
        ->and($restored->before)->toHaveKey('archived_at')
        ->and($restored->after)->toBe(['archived_at' => null])
        ->and($restored->reason)->toBe('Archived by mistake');
});
