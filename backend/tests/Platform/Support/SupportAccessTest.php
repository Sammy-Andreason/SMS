<?php

declare(strict_types=1);

use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\StaffSchools;
use App\Platform\Support\Actions\GrantSupport;
use App\Platform\Support\Livewire\SupportAccess;
use App\Platform\Support\Models\SupportGrant;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;
use Tests\Support\LivewireHttp;

afterEach(function (): void {
    ActsInSchool::none();
});

/** A platform owner (no verified contact needed: support comes from the grant, not a binding). */
function supportOwner(): User
{
    return User::factory()->create(['is_platform_owner' => true]);
}

/**
 * An active grant in $school, unless the attributes say otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function grantIn(School $school, array $attributes = []): SupportGrant
{
    return inSchool($school, fn (): SupportGrant => SupportGrant::factory()->create($attributes));
}

/** @return list<Role> */
function rolesOf(User $user, School $school): array
{
    return inSchool($school, fn (): array => app(SchoolAccess::class)->resolve($user, $school)->roles);
}

/**
 * The school's support.request audit events, oldest first.
 *
 * @return list<AuditEvent>
 */
function supportRequests(School $school): array
{
    return inSchool($school, fn (): array => array_values(AuditEvent::query()->where('action', 'support.request')->orderBy('occurred_at')->orderBy('id')->get()->all()));
}

it('allows the owner while a grant is active, as role support', function (): void {
    // Pins AccessContext::isStaff's Support branch (FINAL-3 N1): a real request under a real grant.
    [$a, $b] = twoSchools();
    $owner = supportOwner();
    grantIn($a);

    expect(rolesOf($owner, $a))->toBe([Role::Support])
        ->and(rolesOf($owner, $b))->toBe([]);

    http()->actingAs($owner);
    // The shell links the owner back to the owner area; nobody else gets the link.
    http()->get("/s/{$a->slug}")->assertOk()->assertSee(route('owner.schools'))->assertSee(__('ui.shell.owner_area'));
    http()->get("/s/{$a->slug}/staff")->assertOk();
    // Support acts for the school admin, but not in what is the admin's alone: granting support is one of those.
    http()->get("/s/{$a->slug}/support")->assertForbidden();

    // The granted school is one the owner may open (FINAL-3 M12): the chooser and "Switch school" list it.
    expect(array_map(fn (School $school): string => $school->id, app(StaffSchools::class)->for($owner)))->toBe([$a->id])
        ->and(app(StaffSchools::class)->hasOtherThan($owner, $b))->toBeTrue()
        ->and(app(StaffSchools::class)->hasOtherThan($owner, $a))->toBeFalse();
    http()->get('/schools')->assertOk()->assertSee("/s/{$a->slug}")->assertDontSee("/s/{$b->slug}");
});

it('denies the owner a school without a grant', function (): void {
    [$a, $b] = twoSchools();
    $owner = supportOwner();
    grantIn($b);

    http()->actingAs($owner);
    http()->get("/s/{$a->slug}")->assertForbidden();
    http()->get("/s/{$a->slug}/staff")->assertForbidden();
    expect(rolesOf($owner, $a))->toBe([]);

    // A grant is for a platform owner only: anyone else stays as they were.
    $other = User::factory()->create();
    expect(rolesOf($other, $b))->toBe([]);

    // An inactive school opens to nobody, a grant or not.
    $b->forceFill(['is_active' => false])->save();
    http()->get("/s/{$b->slug}")->assertForbidden();
});

it('denies after the grant expires', function (): void {
    [$a] = twoSchools();
    $owner = supportOwner();
    grantIn($a, ['expires_at' => now()->addHour()]);

    http()->actingAs($owner);
    http()->get("/s/{$a->slug}")->assertOk();

    http()->travel(61)->minutes();

    http()->get("/s/{$a->slug}")->assertForbidden();
    expect(rolesOf($owner, $a))->toBe([]);
});

it('denies after the grant is revoked, including on the next Livewire update', function (): void {
    [$a] = twoSchools();
    $owner = supportOwner();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $grant = grantIn($a);

    // The owner has the staff list open under support.
    http()->actingAs($owner);
    $page = LivewireHttp::snapshot(http()->get("/s/{$a->slug}/staff"));
    $page = LivewireHttp::nextSnapshot(LivewireHttp::call($page, 'sortBy', ['name'])->assertOk());

    // A school admin revokes it on the support page.
    http()->actingAs($admin);
    $support = LivewireHttp::snapshot(http()->get("/s/{$a->slug}/support")->assertSee(__('support.access.active')));
    $support = LivewireHttp::nextSnapshot(LivewireHttp::call($support, 'askRevoke', [$grant->id])->assertOk()->assertSee(__('support.access.revoke_confirm')));
    LivewireHttp::call($support, 'revoke')->assertOk()->assertSee(__('support.access.revoked'));
    expect(inSchool($a, fn () => $grant->refresh()->revoked_at))->not->toBeNull();

    // The owner's next update is refused, and so is a fresh page.
    http()->actingAs($owner);
    LivewireHttp::call($page, 'sortBy', ['name'])->assertForbidden();
    http()->get("/s/{$a->slug}/staff")->assertForbidden();
});

it('writes an audit event with via=support for each request under support', function (): void {
    [$a] = twoSchools();
    $owner = supportOwner();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    grantIn($a);

    http()->actingAs($owner);
    $page = LivewireHttp::snapshot(http()->get("/s/{$a->slug}/staff"));
    LivewireHttp::call($page, 'sortBy', ['name'])->assertOk();
    // A refused request is a request under support too.
    http()->get("/s/{$a->slug}/support")->assertForbidden();

    $events = supportRequests($a);
    expect($events)->toHaveCount(3);

    foreach ($events as $event) {
        expect($event->via->value)->toBe('support')
            ->and($event->actor_user_id)->toBe($owner->id)
            ->and($event->actor_role)->toBe('support');
    }

    // (jsonb keeps its own key order: compared as maps.)
    expect($events[0]->after)->toEqual(['method' => 'GET', 'path' => "s/{$a->slug}/staff"])
        // A Livewire update is the update endpoint, with the page it came from.
        ->and($events[1]->after['method'] ?? null)->toBe('POST')
        ->and($events[1]->after['page'] ?? null)->toBe("s/{$a->slug}/staff")
        ->and($events[2]->after)->toEqual(['method' => 'GET', 'path' => "s/{$a->slug}/support"]);

    // The school's own staff are not support: nothing is written for their requests.
    http()->actingAs($admin);
    http()->get("/s/{$a->slug}/staff")->assertOk()->assertDontSee(__('ui.shell.owner_area'));
    expect(supportRequests($a))->toHaveCount(3);
});

it('only lets school admins grant support', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    $owner = supportOwner();
    grantIn($a);

    http()->actingAs($principal);
    http()->get("/s/{$a->slug}/support")->assertForbidden();
    http()->actingAs($owner);
    http()->get("/s/{$a->slug}/support")->assertForbidden();

    // The Action refuses on its own, with no access bound (a job, the console).
    expect(fn () => inSchool($a, fn () => app(GrantSupport::class)->handle(4)))->toThrow(AuthorizationException::class);

    http()->actingAs($admin);
    $support = LivewireHttp::snapshot(http()->get("/s/{$a->slug}/support")->assertOk());

    // Only the offered durations.
    LivewireHttp::call($support, 'grant', [], ['hours' => '3'])->assertOk()->assertSee(__('support.access.hours_invalid'));

    LivewireHttp::call($support, 'grant', [], ['hours' => '4'])->assertOk()->assertSee(__('support.access.granted', ['duration' => trans_choice('support.access.hours', 4, ['hours' => 4])]));

    $grants = inSchool($a, fn (): array => SupportGrant::query()->active()->orderBy('created_at')->get()->all());
    // Granting again replaces the grant that was active: one at a time.
    expect($grants)->toHaveCount(1)
        ->and($grants[0]->granted_by_user_id)->toBe($admin->id)
        ->and(abs($grants[0]->expires_at->diffInMinutes(now()->addHours(4))))->toBeLessThan(1);

    $actions = inSchool($a, fn (): array => AuditEvent::query()->where('subject_type', 'platform.support_grant')->orderBy('occurred_at')->pluck('action')->all());
    expect($actions)->toContain('platform.support_grant.created', 'platform.support_grant.updated');
});

it('lists current and past grants with the requests made under them', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $owner = supportOwner();
    // A grant that ran out three days ago, then a new one given on the page.
    $past = grantIn($a, ['created_at' => now()->subDays(3), 'expires_at' => now()->subDays(3)->addHour()]);
    http()->actingAs($admin);
    $support = LivewireHttp::snapshot(http()->get("/s/{$a->slug}/support"));
    LivewireHttp::call($support, 'grant', [], ['hours' => '1'])->assertOk();
    $current = inSchool($a, fn (): SupportGrant => SupportGrant::query()->active()->sole());

    http()->actingAs($owner);
    http()->get("/s/{$a->slug}/staff")->assertOk();
    // A change support made, listed apart from the pages it opened.
    inSchool($a, fn (): AuditEvent => AuditEvent::factory()->create(['via' => 'support', 'action' => 'school.class.updated', 'occurred_at' => now()]));

    http()->actingAs($admin);
    $page = (string) http()->get("/s/{$a->slug}/support")->assertOk()->getContent();
    $section = function (SupportGrant $grant) use ($page): string {
        $start = strpos($page, 'wire:key="grant-'.$grant->id.'"');
        $end = $start === false ? false : strpos($page, '</article>', $start);

        return $start === false || $end === false ? '' : substr($page, $start, $end - $start);
    };

    // The request is listed under the grant it was made in, and the past grant still reads as expired.
    expect($section($current))->toContain(__('support.access.active'))->toContain("s/{$a->slug}/staff")
        ->toContain(__('support.access.changes'))->toContain('school.class.updated')->toContain(__('support.access.requests'))
        ->and($section($past))->toContain(__('support.access.expired'))->toContain(__('support.access.no_requests'))
        ->and($section($past))->not->toContain("s/{$a->slug}/staff");
});

it('keeps at most one unrevoked grant per school in the database', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        // Expired but never revoked still counts as open: granting stamps it first.
        SupportGrant::factory()->create(['expires_at' => now()->subHour()]);
        expectViolation(fn () => SupportGrant::factory()->create(), 'support_grants_one_open');
    });
});

it('stamps every unrevoked grant, expired ones too, before granting, and still shows an expired one as expired', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $expired = grantIn($a, ['created_at' => now()->subHours(3), 'expires_at' => now()->subHours(2)]);

    ActsInSchool::signedIn($a, $admin);
    $new = app(GrantSupport::class)->handle(4);
    ActsInSchool::none();

    expect(inSchool($a, fn () => $expired->refresh()->revoked_at))->not->toBeNull()
        ->and(inSchool($a, fn (): int => SupportGrant::query()->whereNull('revoked_at')->count()))->toBe(1)
        ->and($new->revoked_at)->toBeNull();

    http()->actingAs($admin);
    $page = (string) http()->get("/s/{$a->slug}/support")->assertOk()->getContent();
    expect(substr_count($page, __('support.access.expired')))->toBe(1)
        ->and($page)->not->toContain(__('support.access.revoked_status'));
});

it('answers a grant that loses a race to another as a field error, writing nothing', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    // Another request's grant commits between this one's stamping and its insert.
    $raced = false;
    SupportGrant::creating(function (SupportGrant $grant) use (&$raced): void {
        if (! $raced) {
            $raced = true;
            SupportGrant::factory()->create(['granted_by_user_id' => $grant->granted_by_user_id]);
        }
    });

    ActsInSchool::signedIn($a, $admin);
    expect(refusedWith(fn () => app(GrantSupport::class)->handle(1)))->toBe('hours|support.access.grant_raced');
    ActsInSchool::none();

    expect($raced)->toBeTrue()
        ->and(inSchool($a, fn (): int => SupportGrant::query()->count()))->toBe(0);
});

it('audits a request to the API made under support too', function (): void {
    Fixtures::enable();
    [$a] = twoSchools();
    $owner = supportOwner();
    grantIn($a);

    Sanctum::actingAs($owner);
    http()->getJson("/api/v1/schools/{$a->id}/fixture/things")->assertOk();

    $events = supportRequests($a);
    expect($events)->toHaveCount(1)
        ->and($events[0]->via->value)->toBe('support')
        ->and($events[0]->after)->toEqual(['method' => 'GET', 'path' => "api/v1/schools/{$a->id}/fixture/things"]);
});

it('re-checks the permission on every grant and revoke call, not only on mount', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    $owner = ActsInSchool::userWithRole($a, Role::Support);
    $grant = inSchool($a, fn (): SupportGrant => SupportGrant::query()->sole());
    ActsInSchool::none();

    foreach ([$principal, $owner] as $outsider) {
        foreach ([['grant', []], ['askRevoke', [$grant->id]], ['expand', [$grant->id]]] as [$method, $params]) {
            // Mounted by the school admin, then called by someone who may not (the access is resolved per request).
            ActsInSchool::signedIn($a, $admin);
            $mounted = Livewire::test(SupportAccess::class)->assertOk();
            ActsInSchool::signedIn($a, $outsider);
            $mounted->call($method, ...$params)->assertForbidden();
            ActsInSchool::none();
        }

        // The confirm step too: opened by the admin, confirmed by the outsider.
        ActsInSchool::signedIn($a, $admin);
        $open = Livewire::test(SupportAccess::class)->call('askRevoke', $grant->id)->assertSet('revokingId', $grant->id);
        ActsInSchool::signedIn($a, $outsider);
        $open->call('revoke')->assertForbidden();
        ActsInSchool::none();
    }

    expect(inSchool($a, fn (): array => SupportGrant::query()->get()->map(fn (SupportGrant $g): ?string => $g->revoked_at?->toIso8601String())->all()))
        ->toBe([null]);

    // Positive control: the admin's own confirm revokes it.
    ActsInSchool::signedIn($a, $admin);
    Livewire::test(SupportAccess::class)->call('askRevoke', $grant->id)->call('revoke')->assertOk();
    expect(inSchool($a, fn () => $grant->refresh()->revoked_at))->not->toBeNull();
});

it('lists each grant\'s changes and pages opened with their own limits, so a busy grant crowds out nothing', function (): void {
    [$a] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $older = grantIn($a, ['created_at' => now()->subDays(2), 'expires_at' => now()->subDays(2)->addHour(), 'revoked_at' => now()->subDays(2)->addHour()]);
    $busy = grantIn($a, ['created_at' => now()->subHours(20)]);

    inSchool($a, function () use ($a): void {
        $row = fn (string $action, mixed $at, array $after = []): array => [
            'id' => (string) Str::uuid7(), 'school_id' => $a->id, 'occurred_at' => $at, 'via' => 'support', 'action' => $action,
            'after' => json_encode($after), 'created_at' => now(), 'updated_at' => now(),
        ];

        // The older grant's one change; the busy grant's early change, then more pages opened than the old cap (2000).
        DB::table('audit_events')->insert($row('school.class.updated', now()->subDays(2)->addMinutes(10)));
        DB::table('audit_events')->insert($row('school.subject.updated', now()->subHours(19)));
        foreach (array_chunk(range(1, 2001), 500) as $chunk) {
            DB::table('audit_events')->insert(array_map(
                fn (int $i): array => $row('support.request', now()->subHours(18)->addSeconds($i), ['method' => 'GET', 'path' => "s/{$a->slug}/staff"]),
                $chunk,
            ));
        }
    });

    http()->actingAs($admin);
    $first = http()->get("/s/{$a->slug}/support")->assertOk();
    // The older grant shows its counts until it is opened; then its change is listed.
    expect((string) $first->getContent())->toContain(__('support.access.show_activity', ['changes' => 1, 'requests' => 0]));
    $html = LivewireHttp::call(LivewireHttp::snapshot($first), 'expand', [$older->id])->assertOk()->json('components.0.effects.html');
    $page = is_string($html) ? $html : '';
    $section = function (SupportGrant $grant) use ($page): string {
        $start = strpos($page, 'wire:key="grant-'.$grant->id.'"');
        $end = $start === false ? false : strpos($page, '</article>', $start);

        return $start === false || $end === false ? '' : substr($page, $start, $end - $start);
    };

    expect($section($older))->toContain('school.class.updated');
    expect($section($older))->not->toContain(__('support.access.no_requests'));
    expect($section($busy))->toContain('school.subject.updated');
    // Pages opened are still capped per grant.
    expect(substr_count($section($busy), "s/{$a->slug}/staff"))->toBe(50);
});
