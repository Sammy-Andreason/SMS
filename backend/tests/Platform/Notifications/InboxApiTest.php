<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Platform\Authorization\Role;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\SubjectKind;
use App\Platform\Notifications\Models\InboxNotification;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    Mail::fake();
    fakeSmsInstall();
    app(LoginCodeService::class)->generateCodeUsing(fn (): string => '123456');
});

/**
 * An inbox row in $school for (kind, id), made $minutesAgo minutes ago, its UUIDv7 id from that time so the
 * newest-first order (by id) is certain.
 *
 * @param  array<string, mixed>  $extra
 */
function inboxRow(School $school, SubjectKind $kind, string $recipientId, int $minutesAgo, array $extra = []): InboxNotification
{
    $at = Carbon::now()->subMinutes($minutesAgo);

    return inSchool($school, fn (): InboxNotification => InboxNotification::factory()->create([
        'id' => (string) Str::uuid7($at),
        'recipient_kind' => $kind,
        'recipient_id' => $recipientId,
        'created_at' => $at,
        'updated_at' => $at,
        ...$extra,
    ]));
}

/** A guardian with a child in $school, with $email. */
function inboxGuardian(School $school, string $email): Guardian
{
    return inSchool($school, fn (): Guardian => Guardian::factory()->withChild()->create(['email' => $email]));
}

/**
 * GET the inbox of $school with $token.
 *
 * @return array<mixed>
 */
function inboxOf(School $school, string $token, string $query = ''): array
{
    $json = http()->withToken($token)->getJson("/api/v1/schools/{$school->id}/inbox{$query}")->assertOk()->json();

    return is_array($json) ? $json : [];
}

/**
 * @param  array<mixed>  $page
 * @return list<string> the ids of an inbox page, in order
 */
function inboxIds(array $page): array
{
    $data = is_array($page['data'] ?? null) ? $page['data'] : [];

    return array_values(array_map(fn (mixed $row): string => is_array($row) && is_string($row['id'] ?? null) ? $row['id'] : '', $data));
}

function unreadIn(School $school, string $token): mixed
{
    return http()->withToken($token)->getJson("/api/v1/schools/{$school->id}/inbox/unread-count")->assertOk()->json('unread');
}

it('lists my inbox newest first, for each record I am bound to, and nothing of another parent', function (): void {
    [$a] = twoSchools();
    $mine = inboxGuardian($a, 'pema@example.com');
    // The same person is also a facilitator here: their staff record's notices are theirs too.
    $staff = inSchool($a, function (): Staff {
        $staff = Staff::factory()->create(['email' => 'pema@example.com']);
        StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => Role::Facilitator]);

        return $staff;
    });
    $other = inboxGuardian($a, 'karma@example.com');
    $otherStaff = inSchool($a, fn (): Staff => Staff::factory()->create());

    $old = inboxRow($a, SubjectKind::Guardian, $mine->id, 30, ['student_id' => (string) Str::uuid7(), 'title' => 'Absence: Dorji']);
    $staffRow = inboxRow($a, SubjectKind::Staff, $staff->id, 20);
    $new = inboxRow($a, SubjectKind::Guardian, $mine->id, 10, ['read_at' => now()]);
    inboxRow($a, SubjectKind::Guardian, $other->id, 5);
    inboxRow($a, SubjectKind::Staff, $otherStaff->id, 4);
    // Another parent's row that happens to carry my record's id under another kind is not mine either.
    inboxRow($a, SubjectKind::Student, $mine->id, 3);

    $token = apiSignIn('pema@example.com', (string) Str::uuid());
    $page = inboxOf($a, $token);

    expect(inboxIds($page))->toBe([$new->id, $staffRow->id, $old->id])
        ->and($page['meta'])->toBe(['next_cursor' => null]);

    $rows = apiRowsBy($page['data']);
    expect($rows[$old->id])->toBe([
        'id' => $old->id,
        'type' => 'attendance.absent',
        'title' => 'Absence: Dorji',
        'body' => 'Marked absent at roll call today.',
        'target_kind' => 'attendance.day',
        'target_id' => $old->target_id,
        'student_id' => $old->student_id,
        'read' => false,
        'created_at' => $old->created_at->toIso8601ZuluString(),
    ])->and($rows[$new->id]['read'])->toBeTrue();

    // Pages go to older rows.
    $first = inboxOf($a, $token, '?limit=2');
    expect(inboxIds($first))->toBe([$new->id, $staffRow->id]);
    $cursor = is_array($first['meta']) && is_string($first['meta']['next_cursor']) ? $first['meta']['next_cursor'] : '';
    expect(inboxIds(inboxOf($a, $token, '?limit=2&cursor='.$cursor)))->toBe([$old->id]);
});

it('shows a student their own notices', function (): void {
    [$a] = twoSchools();
    $student = inSchool($a, fn (): Student => Student::factory()->create(['email' => 'dorji@example.com', 'login_enabled' => true]));
    $row = inboxRow($a, SubjectKind::Student, $student->id, 5);
    inboxRow($a, SubjectKind::Guardian, $student->id, 4);

    expect(inboxIds(inboxOf($a, apiSignIn('dorji@example.com', (string) Str::uuid()))))->toBe([$row->id]);
});

it('shows a parent who signs in later the notices written before', function (): void {
    [$a] = twoSchools();
    $guardian = inboxGuardian($a, 'pema@example.com');
    // Written while the guardian had no login at all (S8: keyed by record, not by user).
    $row = inboxRow($a, SubjectKind::Guardian, $guardian->id, 60 * 24);

    $token = apiSignIn('pema@example.com', (string) Str::uuid());

    expect(inboxIds(inboxOf($a, $token)))->toBe([$row->id])
        ->and(unreadIn($a, $token))->toBe(1);
});

it('keeps one school\'s inbox out of another\'s', function (): void {
    [$a, $b] = twoSchools();
    $inA = inboxGuardian($a, 'pema@example.com');
    $inB = inboxGuardian($b, 'pema@example.com');
    $rowA = inboxRow($a, SubjectKind::Guardian, $inA->id, 10);
    $rowB = inboxRow($b, SubjectKind::Guardian, $inB->id, 5);
    // A row of B that names A's guardian record: still B's, never shown in A.
    $stray = inboxRow($b, SubjectKind::Guardian, $inA->id, 4);

    $token = apiSignIn('pema@example.com', (string) Str::uuid());

    expect(inboxIds(inboxOf($a, $token)))->toBe([$rowA->id])
        ->and(inboxIds(inboxOf($b, $token)))->toBe([$rowB->id])
        ->and(unreadIn($a, $token))->toBe(1);

    // B's row under A's prefix is not found, and stays unread.
    foreach ([$rowB, $stray] as $row) {
        http()->withToken($token)->postJson("/api/v1/schools/{$a->id}/inbox/{$row->id}/read")
            ->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    }
    http()->withToken($token)->postJson("/api/v1/schools/{$a->id}/inbox/read-all")->assertNoContent();
    expect(inSchool($b, fn () => InboxNotification::query()->whereNull('read_at')->count()))->toBe(2);

    // A support user holds platform.inbox.view but is no recipient: an empty inbox, not everyone's.
    grantSupport($a);
    $owner = platformOwner('owner@example.com');
    Auth::forgetGuards();
    Sanctum::actingAs($owner);
    expect(http()->getJson("/api/v1/schools/{$a->id}/inbox")->assertOk()->json('data'))->toBe([])
        ->and(http()->getJson("/api/v1/schools/{$a->id}/inbox/unread-count")->assertOk()->json('unread'))->toBe(0);

    // Support has no inbox to mark: reading a notice of the school is a no-op (S125), and another school's is not found.
    $unread = inboxRow($a, SubjectKind::Guardian, $inA->id, 1);
    http()->postJson("/api/v1/schools/{$a->id}/inbox/{$unread->id}/read")->assertNoContent();
    http()->postJson("/api/v1/schools/{$a->id}/inbox/read-all")->assertNoContent();
    expect(inSchool($a, fn () => $unread->fresh()?->read_at))->toBeNull();
    http()->postJson("/api/v1/schools/{$a->id}/inbox/{$rowB->id}/read")
        ->assertNotFound()->assertJsonPath('code', 'resource.not_found');
});

it('closes the inbox to a parent whose only child has left (S150)', function (): void {
    [$a] = twoSchools();
    $guardian = inboxGuardian($a, 'pema@example.com');
    $row = inboxRow($a, SubjectKind::Guardian, $guardian->id, 10);
    $token = apiSignIn('pema@example.com', (string) Str::uuid());
    expect(inboxIds(inboxOf($a, $token)))->toBe([$row->id]);

    inSchool($a, fn () => Student::query()->whereIn('id', GuardianStudent::query()->where('guardian_id', $guardian->id)->select('student_id'))->sole()->forceFill(['status' => StudentStatus::Left])->save());

    http()->withToken($token)->getJson("/api/v1/schools/{$a->id}/inbox")->assertForbidden();
    http()->withToken($token)->getJson("/api/v1/schools/{$a->id}/inbox/unread-count")->assertForbidden();
    http()->withToken($token)->postJson("/api/v1/schools/{$a->id}/inbox/{$row->id}/read")->assertForbidden();
    expect(inSchool($a, fn () => $row->fresh()?->read_at))->toBeNull();
});

it('counts unread and marks one and all read', function (): void {
    [$a] = twoSchools();
    $guardian = inboxGuardian($a, 'pema@example.com');
    $other = inboxGuardian($a, 'karma@example.com');
    $one = inboxRow($a, SubjectKind::Guardian, $guardian->id, 30);
    $two = inboxRow($a, SubjectKind::Guardian, $guardian->id, 20);
    $three = inboxRow($a, SubjectKind::Guardian, $guardian->id, 10);
    $theirs = inboxRow($a, SubjectKind::Guardian, $other->id, 5);
    $token = apiSignIn('pema@example.com', (string) Str::uuid());

    expect(unreadIn($a, $token))->toBe(3);

    Carbon::setTestNow(now()->addMinutes(5));
    http()->withToken($token)->postJson("/api/v1/schools/{$a->id}/inbox/{$one->id}/read")->assertNoContent();
    $readAt = inSchool($a, fn () => $one->fresh()?->read_at) ?? throw new LogicException('Not marked read.');
    expect(unreadIn($a, $token))->toBe(2);

    // Marking it again changes nothing (idempotent by nature, no Idempotency-Key: S18).
    Carbon::setTestNow(now()->addMinutes(5));
    http()->withToken($token)->postJson("/api/v1/schools/{$a->id}/inbox/{$one->id}/read")->assertNoContent();
    expect(inSchool($a, fn () => $one->fresh()?->read_at?->equalTo($readAt)))->toBeTrue();

    http()->withToken($token)->postJson("/api/v1/schools/{$a->id}/inbox/read-all")->assertNoContent();
    expect(unreadIn($a, $token))->toBe(0)
        ->and(inSchool($a, fn () => $one->fresh()?->read_at?->equalTo($readAt)))->toBeTrue()
        ->and(inSchool($a, fn () => [$two->fresh()?->read_at, $three->fresh()?->read_at]))->each->not->toBeNull()
        // Another parent's row is left unread.
        ->and(inSchool($a, fn () => $theirs->fresh()?->read_at))->toBeNull();
});

it('answers 404 when marking another person\'s row read', function (): void {
    [$a] = twoSchools();
    inboxGuardian($a, 'pema@example.com');
    $other = inboxGuardian($a, 'karma@example.com');
    $theirs = inboxRow($a, SubjectKind::Guardian, $other->id, 5);
    $token = apiSignIn('pema@example.com', (string) Str::uuid());

    http()->withToken($token)->postJson("/api/v1/schools/{$a->id}/inbox/{$theirs->id}/read")
        ->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    http()->withToken($token)->postJson("/api/v1/schools/{$a->id}/inbox/".Str::uuid7().'/read')
        ->assertNotFound()->assertJsonPath('code', 'resource.not_found');

    expect(inSchool($a, fn () => $theirs->fresh()?->read_at))->toBeNull();
});

it('adds unread_count per school to /me', function (): void {
    [$a, $b] = twoSchools();
    $inA = inboxGuardian($a, 'pema@example.com');
    $inB = inboxGuardian($b, 'pema@example.com');
    $other = inboxGuardian($a, 'karma@example.com');
    inboxRow($a, SubjectKind::Guardian, $inA->id, 10);
    inboxRow($a, SubjectKind::Guardian, $inA->id, 9);
    inboxRow($a, SubjectKind::Guardian, $inA->id, 8, ['read_at' => now()]);
    inboxRow($a, SubjectKind::Guardian, $other->id, 7);
    inboxRow($b, SubjectKind::Guardian, $inB->id, 6);

    $token = apiSignIn('pema@example.com', (string) Str::uuid());
    $schools = apiRowsBy(http()->withToken($token)->getJson('/api/v1/me')->assertOk()->json('schools'));

    expect($schools[$a->id]['unread_count'])->toBe(2)
        ->and($schools[$b->id]['unread_count'])->toBe(1);
});
