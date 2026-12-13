<?php

declare(strict_types=1);

use App\Modules\Fees\Queries\StudentLookup;
use App\Modules\Fees\Support\ReminderRecipient;
use App\Modules\People\Actions\LinkGuardian;
use App\Modules\People\Actions\SaveGuardian;
use App\Modules\People\Actions\SaveStudentGuardians;
use App\Modules\People\Actions\UnlinkGuardian;
use App\Modules\People\GuardianReuse;
use App\Modules\People\GuardianRole;
use App\Modules\People\Livewire\Students\Create as StudentCreate;
use App\Modules\People\Livewire\Students\Edit as StudentEdit;
use App\Modules\People\Livewire\Students\Index as StudentIndex;
use App\Modules\People\Livewire\Students\Show as StudentShow;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ActsInSchool;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

afterEach(function (): void {
    ActsInSchool::none();
});

/**
 * In school A, with a school admin signed in: Pema and her brother Tashi, whose father Karma (17112233) is primary
 * for both, and Pema's mother Dechen.
 *
 * @return array{school: School, admin: User, pema: Student, tashi: Student, karma: Guardian, dechen: Guardian, link: GuardianStudent}
 */
function unlinkSetup(): array
{
    [$a] = twoSchools();
    $admin = ActsInSchool::setupAdmin($a);
    $pema = Student::factory()->create(['first_name' => 'Pema', 'last_name' => 'Dorji']);
    $tashi = Student::factory()->create(['first_name' => 'Tashi', 'last_name' => 'Dorji']);
    $karma = app(SaveGuardian::class)->handle(['name' => 'Karma', 'phone' => '17112233', 'email' => 'karma@example.com']);
    $dechen = app(SaveGuardian::class)->handle(['name' => 'Dechen', 'phone' => '17445566', 'email' => 'dechen@example.com']);
    $link = app(LinkGuardian::class)->handle($karma, $pema, true, GuardianRole::Father);
    app(LinkGuardian::class)->handle($dechen, $pema, false, GuardianRole::Mother);
    app(LinkGuardian::class)->handle($karma, $tashi, true, GuardianRole::Father);

    return ['school' => $a, 'admin' => $admin, 'pema' => $pema, 'tashi' => $tashi, 'karma' => $karma, 'dechen' => $dechen, 'link' => $link];
}

/** The probe of ResolveSchoolTest: what the signed-in user is in $school, on the real per-request stack. */
/** @return TestResponse<Response> */
function parentProbe(string $token, School $school): TestResponse
{
    return http()->withToken($token)->getJson("/api/v1/schools/{$school->id}/parent-probe");
}

function parentProbeRoute(): void
{
    Mail::fake();
    fakeSmsInstall();
    app(LoginCodeService::class)->generateCodeUsing(fn (): string => '123456');
    Route::middleware(['api', 'auth:sanctum', 'school'])->get('api/v1/schools/{school}/parent-probe', fn (): array => [
        'roles' => array_map(fn (Role $role): string => $role->value, app(AccessContext::class)->roles),
        'guardians' => app(AccessContext::class)->guardianIds,
    ]);
}

/**
 * Ends $link as a school admin of $school would on the staff web, then leaves no one signed in in this process, so
 * the next API request is the parent's own.
 */
function unlinkAsAdmin(School $school, GuardianStudent $link, string $reason): void
{
    // The API request before made the token guard the default; the staff web signs in on the web guard.
    Auth::forgetGuards();
    Auth::shouldUse('web');
    ActsInSchool::setupAdmin($school);
    app(UnlinkGuardian::class)->handle($link, $reason);
    ActsInSchool::none();
    app()->forgetInstance(AccessContext::class);
    Auth::forgetGuards();
}

/** @param  TestResponse<Response>  $response */
function assertNoAccess(TestResponse $response): void
{
    $response->assertStatus(403)->assertJsonPath('code', 'school.forbidden');
}

it('ends a guardian link with a reason and keeps the guardian and the link row', function (): void {
    ['admin' => $admin, 'karma' => $karma, 'link' => $link] = unlinkSetup();
    $karmaBefore = Guardian::query()->findOrFail($karma->id)->getAttributes();

    $ended = app(UnlinkGuardian::class)->handle($link, '  Moved to the other parent  ');

    $stored = GuardianStudent::query()->findOrFail($link->id);
    expect($ended->id)->toBe($link->id)
        ->and($stored->ended_at)->not->toBeNull()
        ->and($stored->ended_by_user_id)->toBe($admin->id)
        ->and($stored->end_reason)->toBe('Moved to the other parent')
        ->and($stored->role)->toBe(GuardianRole::Father)
        // The caller's copy shows what is stored.
        ->and($link->ended_at?->toIso8601String())->toBe($stored->ended_at?->toIso8601String())
        // The guardian is not touched.
        ->and(Guardian::query()->findOrFail($karma->id)->getAttributes())->toBe($karmaBefore);

    $event = AuditEvent::query()->where('subject_id', $link->id)->where('action', 'people.guardian_student.updated')->sole();
    expect($event->reason)->toBe('Moved to the other parent')
        ->and($event->actor_user_id)->toBe($admin->id)
        ->and($event->after)->toMatchArray(['end_reason' => 'Moved to the other parent', 'ended_by_user_id' => $admin->id]);
});

it('refuses a blank reason and a link that is already ended', function (): void {
    ['link' => $link] = unlinkSetup();
    $stale = GuardianStudent::query()->findOrFail($link->id);

    expect(refusedWith(fn () => app(UnlinkGuardian::class)->handle($link, '   ')))->toBe('reason|people.guardian.end_reason_required')
        ->and(refusedWith(fn () => app(UnlinkGuardian::class)->handle($link, str_repeat('x', 256))))->toBe('reason|people.guardian.end_reason_required')
        ->and(GuardianStudent::query()->findOrFail($link->id)->ended_at)->toBeNull();

    app(UnlinkGuardian::class)->handle($link, 'Moved');
    $endedAt = GuardianStudent::query()->findOrFail($link->id)->ended_at?->toIso8601String();

    // A copy read before the unlink still says the link is current: the refusal is found under the lock.
    expect($stale->ended_at)->toBeNull()
        ->and(refusedWith(fn () => app(UnlinkGuardian::class)->handle($stale, 'Again')))->toBe('link|people.guardian.link_ended')
        ->and(refusedWith(fn () => app(UnlinkGuardian::class)->handle($link, 'Again')))->toBe('link|people.guardian.link_ended')
        ->and(GuardianStudent::query()->findOrFail($link->id)->end_reason)->toBe('Moved')
        ->and(GuardianStudent::query()->findOrFail($link->id)->ended_at?->toIso8601String())->toBe($endedAt);

    // The database keeps the end whole: all three or none.
    expect(fn () => DB::transaction(fn () => DB::table('guardian_students')->where('id', $stale->id)->update(['end_reason' => null])))
        ->toThrow(QueryException::class);
});

it('frees the slot and the primary place, so another guardian can take them', function (): void {
    ['pema' => $pema, 'link' => $link] = unlinkSetup();
    $sonam = app(SaveGuardian::class)->handle(['name' => 'Sonam', 'phone' => '17998877', 'email' => 'sonam@example.com']);

    expect(refusedWith(fn () => app(LinkGuardian::class)->handle($sonam, $pema, true, GuardianRole::Father)))->toBe('role|people.guardian.role_taken');

    app(UnlinkGuardian::class)->handle($link, 'Not the father');

    // No primary guardian until one is chosen.
    expect(GuardianStudent::query()->current()->where('student_id', $pema->id)->where('is_primary', true)->exists())->toBeFalse();

    $new = app(LinkGuardian::class)->handle($sonam, $pema, true, GuardianRole::Father);

    $current = GuardianStudent::query()->current()->where('student_id', $pema->id)->orderBy('id')->get();
    expect($current->first(fn (GuardianStudent $l): bool => $l->role === GuardianRole::Father)?->guardian_id)->toBe($sonam->id)
        ->and($current->where('is_primary', true)->pluck('id')->all())->toBe([$new->id]);
});

it('links the same guardian to the same student again as a new link', function (): void {
    ['pema' => $pema, 'karma' => $karma, 'link' => $link] = unlinkSetup();
    app(UnlinkGuardian::class)->handle($link, 'Entered by mistake');

    $again = app(LinkGuardian::class)->handle($karma, $pema, false, GuardianRole::Father);

    [$old, $new] = GuardianStudent::query()->where('guardian_id', $karma->id)->where('student_id', $pema->id)->orderBy('id')->get()->all();
    expect($again->id)->not->toBe($link->id)
        ->and([$old->id, $new->id])->toBe([$link->id, $again->id])
        ->and($old->end_reason)->toBe('Entered by mistake')
        ->and($new->ended_at)->toBeNull()
        ->and($new->is_primary)->toBeFalse()
        ->and($pema->guardians()->pluck('guardians.id')->all())->toContain($karma->id);
});

it('leaves the guardian linked to their other children', function (): void {
    ['pema' => $pema, 'tashi' => $tashi, 'karma' => $karma, 'dechen' => $dechen, 'link' => $link] = unlinkSetup();

    app(UnlinkGuardian::class)->handle($link, 'Moved');

    expect($karma->students()->pluck('students.id')->all())->toBe([$tashi->id])
        ->and($pema->guardians()->pluck('guardians.id')->all())->toBe([$dechen->id])
        ->and($tashi->guardians()->pluck('guardians.id')->all())->toBe([$karma->id])
        ->and(GuardianStudent::query()->current()->where('student_id', $tashi->id)->sole()->is_primary)->toBeTrue();
});

it('stops the unlinked parent being a parent of the child at once, without a new sign-in', function (): void {
    parentProbeRoute();
    [$a] = twoSchools();
    [$pema, $karma] = inSchool($a, function (): array {
        $pema = Student::factory()->create(['first_name' => 'Pema']);
        $karma = Guardian::factory()->create(['name' => 'Karma', 'email' => 'karma@example.com']);

        return [$pema, $karma];
    });
    $link = inSchool($a, fn (): GuardianStudent => app(LinkGuardian::class)->handle($karma, $pema, true, GuardianRole::Father));

    // The token is made before the unlink, and never again.
    $token = apiSignIn('karma@example.com', (string) Str::uuid());
    parentProbe($token, $a)->assertOk()->assertJsonPath('roles', ['parent'])->assertJsonPath('guardians', [$karma->id]);

    unlinkAsAdmin($a, $link, 'Not the father');

    // The next request: no parent role, so no access at all here (Karma holds nothing else).
    assertNoAccess(parentProbe($token, $a));
    expect(inSchool($a, fn (): array => $karma->students()->pluck('students.id')->all()))->toBe([])
        // The binding stays (it is never deleted for this); linking the parent again gives the role back at once.
        ->and(inSchool($a, fn (): int => DB::table('school_logins')->where('guardian_id', $karma->id)->count()))->toBe(1);

    inSchool($a, fn (): GuardianStudent => app(LinkGuardian::class)->handle($karma, $pema, false, GuardianRole::Father));
    parentProbe($token, $a)->assertOk()->assertJsonPath('roles', ['parent']);
});

it('keeps the parent for a sibling at the same school and for a child at another school', function (): void {
    parentProbeRoute();
    [$a, $b] = twoSchools();
    $make = function (string ...$names): array {
        $karma = Guardian::factory()->create(['name' => 'Karma', 'email' => 'karma@example.com']);
        $links = [];
        foreach ($names as $name) {
            $links[$name] = app(LinkGuardian::class)->handle($karma, Student::factory()->create(['first_name' => $name]), true, GuardianRole::Father);
        }

        return $links;
    };
    $inA = inSchool($a, fn (): array => $make('Pema', 'Tashi'));
    inSchool($b, fn (): array => $make('Yeshi'));
    $token = apiSignIn('karma@example.com', (string) Str::uuid());

    unlinkAsAdmin($a, $inA['Pema'], 'Moved');

    parentProbe($token, $a)->assertOk()->assertJsonPath('roles', ['parent']);
    parentProbe($token, $b)->assertOk()->assertJsonPath('roles', ['parent']);

    unlinkAsAdmin($a, $inA['Tashi'], 'Moved');

    assertNoAccess(parentProbe($token, $a));
    parentProbe($token, $b)->assertOk()->assertJsonPath('roles', ['parent']);
});

/*
 * Two connections, as two requests. The other process is an unlink of Pema's father (Karma): it locks Pema's row
 * and ends the link, its transaction still open. A link of Sonam into the Father slot on this connection takes the
 * same lock first, so it waits, then sees the slot free and takes it: never a refusal read from a link that is
 * about to end, and never two fathers.
 */
it('lets an unlink and a link on one student take turns', function (): void {
    $school = null;
    $holder = null;
    $user = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        $user = User::factory()->create();
        app(CurrentSchool::class)->set($school);
        $pema = Student::factory()->create(['first_name' => 'Pema']);
        $karma = Guardian::factory()->create(['name' => 'Karma']);
        $sonam = Guardian::factory()->create(['name' => 'Sonam']);
        $link = app(LinkGuardian::class)->handle($karma, $pema, false, GuardianRole::Father);

        $holder = RaceHolder::start('unlink_guardian_race_holder', <<<'PHP'
            $pdo->prepare('select id from students where id = ? for no key update')->execute([$c['student']]);
            $pdo->prepare("update guardian_students set ended_at = now(), ended_by_user_id = ?, end_reason = 'Moved' where id = ?")->execute([$c['user'], $c['link']]);
            echo 'ended';
            PHP, ['school' => $school->id, 'student' => $pema->id, 'link' => $link->id, 'user' => $user->id]);

        $new = app(LinkGuardian::class)->handle($sonam, $pema, false, GuardianRole::Father);

        expect($holder->output())->toBe('ended')
            ->and(GuardianStudent::query()->current()->where('student_id', $pema->id)->pluck('id')->all())->toBe([$new->id])
            ->and(GuardianStudent::query()->findOrFail($link->id)->end_reason)->toBe('Moved');
    } finally {
        $holder?->close();
        RaceConnection::close($school, function () use ($user): void {
            GuardianStudent::query()->get()->each(fn (GuardianStudent $row) => $row->delete());
            Guardian::query()->get()->each(fn (Guardian $row) => $row->delete());
            Student::query()->get()->each(fn (Student $row) => $row->delete());
            $user?->delete();
        });
    }
});

it('shows no ended link in the list, the record, the edit tab, the import match or the sibling offer', function (): void {
    ['school' => $a, 'pema' => $pema, 'karma' => $karma, 'link' => $link] = unlinkSetup();
    app(UnlinkGuardian::class)->handle($link, 'Moved');

    // The list names no guardian at all; the record's parents and the edit tab show only Dechen.
    Livewire::test(StudentIndex::class)->assertDontSee('Karma');
    $record = Livewire::test(StudentShow::class, ['student' => $pema])->set('tab', 'parents');
    $summary = $record->viewData('summary');
    $parents = is_array($summary) && is_array($summary['parents'] ?? null) ? array_column($summary['parents'], 'value') : [];
    expect($parents)->toContain('Dechen')->and(in_array('Karma', $parents, true))->toBeFalse();
    $edit = Livewire::test(StudentEdit::class, ['student' => $pema]);
    $edit->assertSet('guardians.father.name', '');
    $edit->assertSet('guardians.mother.name', 'Dechen');
    $edit->assertSet('primaryGuardian', '');

    // The sibling offer: Karma's phone in Pema's free Father slot is a guardian the school has, so it is asked
    // about (not treated as the one already in the slot), and a yes links him again as a new link.
    $form = Livewire::test(StudentEdit::class, ['student' => $pema])->set('tab', 'parents')
        ->set('guardians.father.name', 'Karma')->set('guardians.father.phone', '17112233')->call('save');
    $form->assertSet('reuseQuestion.guardianId', $karma->id);
    $form->call('confirmReuse');
    $form->assertHasNoErrors();
    $links = GuardianStudent::query()->where('student_id', $pema->id)->where('guardian_id', $karma->id)->orderBy('id')->get()->all();
    expect($links)->toHaveCount(2);
    [$ended, $relinked] = $links;
    expect($ended->end_reason)->toBe('Moved')->and($relinked->ended_at)->toBeNull();

    // The add form's offer names the guardian the school has, whatever links ended.
    Livewire::test(StudentCreate::class)->set('details.firstName', 'Yeshi')->set('details.lastName', 'Dorji')->set('details.admissionNo', 'A-900')
        ->call('next')->call('next')->set('guardians.father.name', 'Karma')->set('guardians.father.phone', '17112233')->call('next')
        ->assertSet('reuseQuestion.guardianId', $karma->id);

    // The import's match (SaveStudentGuardians with every reuse accepted): Karma is reused, and the ended link
    // neither blocks nor is revived.
    app(UnlinkGuardian::class)->handle($relinked, 'Moved again');
    app(SaveStudentGuardians::class)->handle($pema, ['father' => ['name' => 'Karma', 'phone' => '17112233']], 'father', [], GuardianReuse::Accept);
    $rows = GuardianStudent::query()->where('student_id', $pema->id)->where('guardian_id', $karma->id)->orderBy('id')->get();
    expect($rows)->toHaveCount(3)
        ->and($rows->whereNull('ended_at')->sole()->id)->toBe($rows->last()?->id)
        ->and(Guardian::query()->where('phone', '+97517112233')->count())->toBe(1);
});

it('sends no fee reminder or receipt to an unlinked parent', function (): void {
    ['pema' => $pema, 'tashi' => $tashi, 'karma' => $karma, 'dechen' => $dechen, 'link' => $link] = unlinkSetup();
    expect(ReminderRecipient::forStudents([$pema->id])[$pema->id]->id)->toBe($karma->id);

    app(UnlinkGuardian::class)->handle($link, 'Moved');

    // No primary any more: the first of the slots with a phone, Dechen; never Karma.
    expect(array_map(fn (Guardian $g): string => $g->id, ReminderRecipient::forStudents([$pema->id, $tashi->id])))->toBe([$pema->id => $dechen->id, $tashi->id => $karma->id])
        // The payment screen's search by a guardian's phone and its sibling split read only current links.
        ->and(array_map(fn (Student $s): string => $s->id, StudentLookup::find('17112233')))->toBe([$tashi->id])
        ->and(StudentLookup::siblings($tashi->id))->toBe([])
        ->and(StudentLookup::siblings($pema->id))->toBe([]);

    $mother = GuardianStudent::query()->current()->where('student_id', $pema->id)->sole();
    app(UnlinkGuardian::class)->handle($mother, 'Moved');
    expect(ReminderRecipient::forStudents([$pema->id]))->toBe([]);
});

it('refuses the unlink from a facilitator, and from another school', function (): void {
    [$a, $b] = twoSchools();
    $links = [];
    foreach ([$a, $b] as $school) {
        $links[] = inSchool($school, fn (): GuardianStudent => app(LinkGuardian::class)->handle(Guardian::factory()->create(), Student::factory()->create(), true, GuardianRole::Father));
    }

    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Facilitator));
    expect(fn () => app(UnlinkGuardian::class)->handle($links[0], 'Moved'))->toThrow(AuthorizationException::class);

    // A job or the console: nobody acting.
    app()->forgetInstance(AccessContext::class);
    expect(fn () => app(UnlinkGuardian::class)->handle($links[0], 'Moved'))->toThrow(AuthorizationException::class);

    ActsInSchool::setupAdmin($a);
    expect(refusedWith(fn () => app(UnlinkGuardian::class)->handle($links[1], 'Moved')))->toBe('link|people.guardian.link_not_found');

    expect(GuardianStudent::query()->findOrFail($links[0]->id)->ended_at)->toBeNull()
        ->and(inSchool($b, fn () => GuardianStudent::query()->findOrFail($links[1]->id)->ended_at))->toBeNull();
});

/**
 * Writes $values on the link straight to the table, as the app role: 'changed', or 'refused' by the ended-link freeze.
 *
 * @param  array<string, mixed>  $values
 */
function linkUpdate(string $id, array $values): string
{
    try {
        DB::transaction(fn () => DB::table('guardian_students')->where('id', $id)->update($values));
    } catch (QueryException $e) {
        return str_contains($e->getMessage(), 'guardian_students_frozen_once_ended_at') ? 'refused' : $e->getMessage();
    }

    return 'changed';
}

// Review M0: ended_at decides the parent role, so the database keeps an ended link as it is, whoever writes it.
it('never changes an ended link at the database, for the app role', function (): void {
    ['pema' => $pema, 'link' => $link] = unlinkSetup();
    app(UnlinkGuardian::class)->handle($link, 'Moved');

    expect(linkUpdate($link->id, ['ended_at' => null, 'ended_by_user_id' => null, 'end_reason' => null]))->toBe('refused')
        ->and(linkUpdate($link->id, ['end_reason' => 'Another reason']))->toBe('refused')
        ->and(linkUpdate($link->id, ['is_primary' => false]))->toBe('refused')
        ->and(linkUpdate($link->id, ['relationship' => 'Uncle']))->toBe('refused')
        ->and(GuardianStudent::query()->findOrFail($link->id)->end_reason)->toBe('Moved');

    // A current link changes as before, and is ended once.
    $current = GuardianStudent::query()->current()->where('student_id', $pema->id)->sole();
    expect(linkUpdate($link->id, ['relationship' => 'Aunt']))->toBe('refused')
        ->and(DB::transaction(fn (): int => DB::table('guardian_students')->where('id', $current->id)->update(['relationship' => 'Aunt'])))->toBe(1);
});

/*
 * Review M4: the other side of the turn-taking. This connection's unlink, its transaction still open, holds Pema's
 * row: another request locking that row the way LinkGuardian does waits for it, and goes on once it commits.
 */
it('holds the student row from an unlink until it commits', function (): void {
    $school = null;
    $holder = null;
    $user = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        $user = User::factory()->create();
        app(CurrentSchool::class)->set($school);
        Auth::guard('web')->setUser($user);
        app()->instance(AccessContext::class, new AccessContext($user->id, [Role::SchoolAdmin], null, [], null, app(PermissionRegistry::class)));
        $pema = Student::factory()->create(['first_name' => 'Pema']);
        $link = app(LinkGuardian::class)->handle(Guardian::factory()->create(['name' => 'Karma']), $pema, false, GuardianRole::Father);

        DB::beginTransaction();
        app(UnlinkGuardian::class)->handle($link, 'Moved');
        $holder = RaceHolder::startBlocked('unlink_guardian_lock_holder', <<<'PHP'
            $pdo->prepare('select id from students where id = ? for no key update')->execute([$c['student']]);
            echo 'locked';
            PHP, ['school' => $school->id, 'student' => $pema->id]);
        DB::commit();

        expect($holder->output())->toBe('locked')
            ->and(GuardianStudent::query()->findOrFail($link->id)->end_reason)->toBe('Moved');
    } finally {
        app()->forgetInstance(AccessContext::class);
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $holder?->close();
        RaceConnection::close($school, function (): void {
            GuardianStudent::query()->get()->each(fn (GuardianStudent $row) => $row->delete());
            Guardian::query()->get()->each(fn (Guardian $row) => $row->delete());
            Student::query()->get()->each(fn (Student $row) => $row->delete());
        });
        $user?->delete();
    }
});
