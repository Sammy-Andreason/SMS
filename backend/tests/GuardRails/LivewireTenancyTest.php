<?php

declare(strict_types=1);

use App\Modules\People\Actions\ArchiveStaff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Mechanisms\HandleComponents\CorruptComponentPayloadException;
use Tests\Fixtures\Livewire\FixtureTable;
use Tests\Fixtures\Models\FixtureParent;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;
use Tests\Support\LivewireHttp;

/**
 * ARCHITECTURE 1.6 (Review Focus 6): every Livewire update re-applies the web tenant middleware and the route's
 * `can:` permission against the page's original route. Driven over real HTTP: Livewire::test() skips persistent
 * middleware, so only these requests prove it.
 */
beforeEach(function (): void {
    Fixtures::enable();
});

/** An open fixture parent in $school. */
function openThing(School $school, string $name = 'thing'): FixtureParent
{
    return inSchool($school, fn (): FixtureParent => FixtureParent::factory()->create(['name' => $name, 'status' => 'open']));
}

function thingStatus(School $school, FixtureParent $thing): ?string
{
    $status = inSchool($school, fn (): mixed => FixtureParent::query()->whereKey($thing->id)->value('status'));

    return is_string($status) ? $status : null;
}

/** The FixtureTable page for $school, opened as $user, and its component snapshot. */
function openTable(User $user, School $school): string
{
    http()->actingAs($user);

    return LivewireHttp::snapshot(http()->get("/s/{$school->slug}/fixture/things"));
}

it('returns 403 when a user opens another school\'s slug', function (): void {
    [$a, $b] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    http()->actingAs($user);

    // Positive control: the user's own school opens.
    http()->get("/s/{$a->slug}/fixture/things")->assertOk();
    http()->get("/s/{$a->slug}")->assertOk();

    http()->get("/s/{$b->slug}/fixture/things")->assertForbidden();
    http()->get("/s/{$b->slug}")->assertForbidden();
    // An unknown slug looks exactly like a school the user is not in.
    http()->get('/s/no-such-school')->assertForbidden();
});

it('returns 403 on a Livewire update after the staff member is archived mid-session', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::Facilitator, 'archived@example.com');
    // Someone else stays school admin, so the facilitator can be archived.
    ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $snapshot = openTable($user, $a);

    // Positive control: before the change, an update goes through.
    $snapshot = LivewireHttp::nextSnapshot(LivewireHttp::call($snapshot, 'sortBy', ['name'])->assertOk());

    inSchool($a, fn () => app(ArchiveStaff::class)->handle(ActsInSchool::staffOf($a, 'archived@example.com')));

    LivewireHttp::call($snapshot, 'sortBy', ['name'])->assertForbidden();
});

it('returns 403 on a Livewire update once only a parent role is left, even for a permission parents hold', function (): void {
    [$a] = twoSchools();
    // The same screen behind a permission the parent role holds, so the tenant middleware is the only refusal.
    Route::middleware(['web', 'auth', 'school.web'])->prefix('s/{school:slug}/probe')->group(function (): void {
        Route::livewire('children', FixtureTable::class)->middleware('can:app.children.view');
    });
    $user = ActsInSchool::userWithRole($a, Role::Facilitator, 'staff-and-parent@example.com');
    ActsInSchool::userWithRole($a, Role::Parent, 'staff-and-parent@example.com');
    ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    http()->actingAs($user);
    $snapshot = LivewireHttp::snapshot(http()->get("/s/{$a->slug}/probe/children"));

    // Positive control: as staff (and parent), an update goes through.
    $snapshot = LivewireHttp::nextSnapshot(LivewireHttp::call($snapshot, 'sortBy', ['name'])->assertOk());

    inSchool($a, fn () => app(ArchiveStaff::class)->handle(ActsInSchool::staffOf($a, 'staff-and-parent@example.com')));

    LivewireHttp::call($snapshot, 'sortBy', ['name'])->assertForbidden();
    http()->get("/s/{$a->slug}/probe/children")->assertForbidden();
});

it('returns 403 on a Livewire update after the school is deactivated mid-session', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $snapshot = openTable($user, $a);
    $snapshot = LivewireHttp::nextSnapshot(LivewireHttp::call($snapshot, 'sortBy', ['name'])->assertOk());

    $a->forceFill(['is_active' => false])->save();

    LivewireHttp::call($snapshot, 'sortBy', ['name'])->assertForbidden();
});

it('returns 403 on a Livewire update when the role behind the route permission is removed', function (): void {
    [$a] = twoSchools();
    // Facilitator gives the route's fixture.things.view; librarian gives a role here but not that permission.
    $user = ActsInSchool::userWithRole($a, Role::Facilitator, 'roles@example.com');
    $staff = ActsInSchool::staffOf($a, 'roles@example.com');
    inSchool($a, fn () => StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => Role::Librarian]));
    $snapshot = openTable($user, $a);
    $snapshot = LivewireHttp::nextSnapshot(LivewireHttp::call($snapshot, 'sortBy', ['name'])->assertOk());

    inSchool($a, fn () => StaffRole::query()->where('staff_id', $staff->id)->where('role', Role::Facilitator->value)->firstOrFail()->delete());

    // The tenant middleware still finds a role (librarian); the route's `can:` refuses the update.
    LivewireHttp::call($snapshot, 'sortBy', ['name'])->assertForbidden();
});

it('rejects a Livewire update whose school was tampered to another school', function (): void {
    [$a, $b] = twoSchools();
    // Admin in both, so only the snapshot's integrity stands between a tampered path and a write in B.
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin, 'both@example.com');
    ActsInSchool::userWithRole($b, Role::SchoolAdmin, 'both@example.com');
    $theirs = openThing($b);
    $snapshot = openTable($user, $a);

    $tampered = LivewireHttp::withPath($snapshot, "s/{$b->slug}/fixture/things");
    $response = LivewireHttp::call($tampered, 'runRowAction', ['close', $theirs->id, 'tampered school']);

    // Refused by the snapshot checksum itself, not by some unrelated failure.
    expect($response->exception)->toBeInstanceOf(CorruptComponentPayloadException::class)
        ->and($response->getStatusCode())->toBeGreaterThanOrEqual(400)
        ->and(thingStatus($b, $theirs))->toBe('open');

    // Untampered, the same call from A's page cannot reach B's row either: it is not in A.
    LivewireHttp::call($snapshot, 'runRowAction', ['close', $theirs->id, 'from school A'])->assertNotFound();
    expect(thingStatus($b, $theirs))->toBe('open');
});

it('rejects tampering with a #[Locked] id property', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $asked = openThing($a, 'asked');
    $other = openThing($a, 'other');
    $snapshot = openTable($user, $a);
    $snapshot = LivewireHttp::nextSnapshot(LivewireHttp::call($snapshot, 'askRowAction', ['close', $asked->id])->assertOk());

    // The dialog was opened for $asked; the client swaps the locked row id for $other before confirming.
    $response = LivewireHttp::call($snapshot, 'confirmRowAction', updates: ['confirmingRowId' => $other->id, 'reason' => 'swapped row']);

    expect($response->exception)->toBeInstanceOf(CannotUpdateLockedPropertyException::class)
        ->and($response->getStatusCode())->toBeGreaterThanOrEqual(400)
        ->and(thingStatus($a, $other))->toBe('open')
        ->and(thingStatus($a, $asked))->toBe('open');
});

it('keeps two tabs on two schools writing to their own school', function (): void {
    [$a, $b] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin, 'two-tabs@example.com');
    ActsInSchool::userWithRole($b, Role::SchoolAdmin, 'two-tabs@example.com');
    $a1 = openThing($a, 'a1');
    $a2 = openThing($a, 'a2');
    $b1 = openThing($b, 'b1');
    $b2 = openThing($b, 'b2');

    $tabA = openTable($user, $a);
    $tabB = openTable($user, $b);

    // Interleaved: A, B, A, B. Each update runs in the school of the page it came from.
    $tabA = LivewireHttp::nextSnapshot(LivewireHttp::call($tabA, 'runRowAction', ['close', $a1->id, 'tab A first'])->assertOk());
    $tabB = LivewireHttp::nextSnapshot(LivewireHttp::call($tabB, 'runRowAction', ['close', $b1->id, 'tab B first'])->assertOk());
    // Each tab's other-school row is not found, even though the user is admin in both.
    LivewireHttp::call($tabA, 'runRowAction', ['close', $b2->id, 'tab A reaching B'])->assertNotFound();
    LivewireHttp::call($tabB, 'runRowAction', ['close', $a2->id, 'tab B reaching A'])->assertNotFound();
    LivewireHttp::call($tabA, 'runRowAction', ['close', $a2->id, 'tab A second'])->assertOk();
    LivewireHttp::call($tabB, 'runRowAction', ['close', $b2->id, 'tab B second'])->assertOk();

    expect([thingStatus($a, $a1), thingStatus($a, $a2), thingStatus($b, $b1), thingStatus($b, $b2)])
        ->toBe(['closed', 'closed', 'closed', 'closed'])
        // And nothing leaked across: A sees only its two rows, B only its two.
        ->and(inSchool($a, fn (): array => FixtureParent::query()->orderBy('name')->pluck('name')->all()))->toBe(['a1', 'a2'])
        ->and(inSchool($b, fn (): array => FixtureParent::query()->orderBy('name')->pluck('name')->all()))->toBe(['b1', 'b2']);
});

it('runs each component of one batched update in the school of its own page', function (): void {
    [$a, $b] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin, 'batched@example.com');
    ActsInSchool::userWithRole($b, Role::SchoolAdmin, 'batched@example.com');
    $a1 = openThing($a, 'a1');
    $a2 = openThing($a, 'a2');
    $b1 = openThing($b, 'b1');
    $b2 = openThing($b, 'b2');

    $tabA = openTable($user, $a);
    $tabB = openTable($user, $b);

    // One request, two components: A's snapshot then B's. Livewire re-applies the persistent middleware when the
    // route differs from the previous component's, so each runs under its own school.
    LivewireHttp::callMany([
        ['snapshot' => $tabA, 'method' => 'runRowAction', 'params' => ['close', $a1->id, 'batched in A']],
        ['snapshot' => $tabB, 'method' => 'runRowAction', 'params' => ['close', $b1->id, 'batched in B']],
    ])->assertOk();

    expect([thingStatus($a, $a1), thingStatus($b, $b1)])->toBe(['closed', 'closed']);

    // The same batch with each component reaching for the other school's row: neither finds it, nothing is written.
    LivewireHttp::callMany([
        ['snapshot' => $tabA, 'method' => 'runRowAction', 'params' => ['close', $b2->id, 'A reaching B']],
        ['snapshot' => $tabB, 'method' => 'runRowAction', 'params' => ['close', $a2->id, 'B reaching A']],
    ])->assertNotFound();
    // B first, then A reaching B: the school of the component before does not carry over.
    LivewireHttp::callMany([
        ['snapshot' => $tabB, 'method' => 'sortBy', 'params' => ['name']],
        ['snapshot' => $tabA, 'method' => 'runRowAction', 'params' => ['close', $b2->id, 'A after B']],
    ])->assertNotFound();

    expect([thingStatus($a, $a2), thingStatus($b, $b2)])->toBe(['open', 'open']);
});

it('leaves no school, access or user id set after a Livewire update', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $snapshot = openTable($user, $a);

    LivewireHttp::call($snapshot, 'sortBy', ['name'])->assertOk();

    expect(app(CurrentSchool::class)->id())->toBeNull()
        ->and(dbSchoolSetting())->toBe('')
        ->and(Context::has('user_id'))->toBeFalse()
        ->and(app()->bound(AccessContext::class))->toBeFalse();
});
