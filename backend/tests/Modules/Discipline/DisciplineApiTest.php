<?php

declare(strict_types=1);

use App\Modules\Discipline\Models\DisciplineNote;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Role;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Notifications\Models\InboxNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\DisciplineFixture;
use Tests\TestCase;

beforeEach(function (): void {
    Mail::fake();
    fakeSmsInstall();
    app(LoginCodeService::class)->generateCodeUsing(fn (): string => '123456');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** The test case, calling as the holder of $token (the guards forgotten, so the token is read again). */
function disciplineAs(string $token): TestCase
{
    Auth::forgetGuards();

    return http()->withToken($token);
}

/** Signs $email in to the app on a new device and returns the token. */
function disciplineToken(string $email): string
{
    return apiSignIn($email, (string) Str::uuid());
}

/**
 * Posts a note about $student as the holder of $token.
 *
 * @param  array<string, mixed>  $overrides
 * @return TestResponse<Response>
 */
function disciplinePost(DisciplineFixture $f, string $token, string $student, array $overrides = []): TestResponse
{
    return disciplineAs($token)->postJson(
        "/api/v1/schools/{$f->school->id}/discipline/notes",
        ['id' => (string) Str::uuid7(), 'student_id' => $student, ...DisciplineFixture::input($overrides)],
    );
}

/**
 * The id of the note a create answered with.
 *
 * @param  TestResponse<Response>  $response
 */
function disciplineNoteId(TestResponse $response): string
{
    $id = $response->assertSuccessful()->json('id');

    return is_string($id) ? $id : throw new LogicException('The create answered with no id.');
}

/**
 * The ids of a list page at $path, in order.
 *
 * @return list<string>
 */
function disciplineIds(string $token, string $path): array
{
    $ids = disciplineAs($token)->getJson($path)->assertOk()->json('data.*.id');

    return array_values(array_filter(is_array($ids) ? $ids : [], 'is_string'));
}

it('adds a note through the API and answers with the note', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    $dawa = disciplineToken('dawa@example.com');

    $response = disciplinePost($f, $dawa, $f->karma, ['severity' => 'serious', 'action_taken' => 'parents_informed'])->assertCreated();

    expect($response->json())->toMatchArray([
        'student_id' => $f->karma,
        'student_name' => 'Karma Wangmo',
        'author_staff_id' => $f->dawa,
        'author_name' => 'Dawa Lhamo',
        'day' => '2026-11-09',
        'category' => 'homework',
        'category_label' => 'Homework not done',
        'what_happened' => 'Did not bring the maths homework again.',
        'action_taken' => 'parents_informed',
        'action_taken_label' => 'Parents informed',
        'severity' => 'serious',
        'read_by_parents_at' => null,
        'parent_reply' => null,
        'withdrawn' => false,
        'withdrawn_at' => null,
        'withdraw_reason' => null,
    ]);

    // Another day is refused with its code.
    disciplinePost($f, $dawa, $f->karma, ['day' => '2026-11-05'])->assertStatus(422)->assertJsonPath('code', 'discipline.day_not_allowed');
});

it('repeats a create with the same id as the same note', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    $dawa = disciplineToken('dawa@example.com');
    $id = (string) Str::uuid7();
    $body = ['id' => $id, 'student_id' => $f->karma, ...DisciplineFixture::input()];

    disciplineAs($dawa)->postJson("/api/v1/schools/{$a->id}/discipline/notes", $body)->assertCreated()->assertJsonPath('id', $id);
    // A retry, even a day later when the day would no longer be allowed, is the same note and tells nobody again.
    Carbon::setTestNow(Carbon::parse(DisciplineFixture::MONDAY)->addDays(2));
    disciplineAs($dawa)->postJson("/api/v1/schools/{$a->id}/discipline/notes", $body)->assertOk()->assertJsonPath('id', $id);

    inSchool($a, function (): void {
        expect(DisciplineNote::query()->count())->toBe(1)
            ->and(InboxNotification::query()->where('type', 'discipline.note_added')->count())->toBe(2);
    });
});

it('answers 409 resource.id_conflict to a create retried with another author\'s note id, and shows nothing of it (C1-m2)', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    $id = (string) Str::uuid7();
    $body = ['id' => $id, 'student_id' => $f->karma, ...DisciplineFixture::input()];
    disciplineAs(disciplineToken('dawa@example.com'))->postJson("/api/v1/schools/{$a->id}/discipline/notes", $body)->assertCreated();

    // Sonam may add notes but did not write this one, and may not see it (Karma is in Dawa's section).
    $response = disciplineAs(disciplineToken('sonam@example.com'))->postJson("/api/v1/schools/{$a->id}/discipline/notes", $body)
        ->assertStatus(409)
        ->assertJsonPath('code', 'resource.id_conflict');
    expect($response->getContent())->not->toContain('maths');
    inSchool($a, fn () => expect(DisciplineNote::query()->count())->toBe(1));
});

it('lets a parent read their child\'s notes, acknowledge once and reply once', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    $note = disciplineNoteId(disciplinePost($f, disciplineToken('dawa@example.com'), $f->karma)->assertCreated());
    $pema = disciplineToken('pema@example.com');
    $base = "/api/v1/schools/{$a->id}/children/{$f->karma}/discipline-notes";

    expect(disciplineIds($pema, $base))->toBe([$note]);

    // The key is required; then the first acknowledgement stands and the same key replays it.
    disciplineAs($pema)->postJson("{$base}/{$note}/acknowledge", ['reply' => 'Thank you'])->assertStatus(400);
    $first = disciplineAs($pema)->withHeader('Idempotency-Key', 'ack-1')->postJson("{$base}/{$note}/acknowledge", ['reply' => 'Thank you'])->assertOk();
    expect($first->json('read_by_parents_at'))->toBeString()->and($first->json('parent_reply'))->toBe('Thank you');
    disciplineAs($pema)->withHeader('Idempotency-Key', 'ack-1')->postJson("{$base}/{$note}/acknowledge", ['reply' => 'Thank you'])
        ->assertOk()->assertHeader('Idempotent-Replay', 'true');
    disciplineAs($pema)->withHeader('Idempotency-Key', 'ack-2')->postJson("{$base}/{$note}/acknowledge", ['reply' => 'More'])
        ->assertStatus(409)->assertJsonPath('code', 'discipline.already_acknowledged');

    // The student sees her own notes, the answer included.
    $karma = disciplineToken('karma@example.com');
    $mine = disciplineAs($karma)->getJson("/api/v1/schools/{$a->id}/student/me/discipline-notes")->assertOk();
    expect($mine->json('data.0.id'))->toBe($note)->and($mine->json('data.0.parent_reply'))->toBe('Thank you');
});

it('lists school-wide notes with the serious-only and not-yet-read filters for the principal', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    $dawa = disciplineToken('dawa@example.com');
    $minor = disciplineNoteId(disciplinePost($f, $dawa, $f->karma));
    Carbon::setTestNow(Carbon::parse(DisciplineFixture::MONDAY)->addMinute());
    $serious = disciplineNoteId(disciplinePost($f, $dawa, $f->karma, ['severity' => 'serious']));
    Carbon::setTestNow(Carbon::parse(DisciplineFixture::MONDAY)->addMinutes(2));
    $ugyen = disciplineToken('ugyen@example.com');
    $tashi = disciplineNoteId(disciplinePost($f, $ugyen, $f->tashi, ['severity' => 'serious']));
    // Kinley reads the note about Tashi.
    disciplineAs(disciplineToken('kinley@example.com'))->withHeader('Idempotency-Key', 'k1')
        ->postJson("/api/v1/schools/{$a->id}/children/{$f->tashi}/discipline-notes/{$tashi}/acknowledge")->assertOk();

    $list = "/api/v1/schools/{$a->id}/discipline/notes";
    // Newest first.
    expect(disciplineIds($ugyen, $list))->toBe([$tashi, $serious, $minor])
        ->and(disciplineIds($ugyen, "{$list}?serious=1"))->toBe([$tashi, $serious])
        ->and(disciplineIds($ugyen, "{$list}?unread=1"))->toBe([$serious, $minor])
        ->and(disciplineIds($ugyen, "{$list}?serious=1&unread=1"))->toBe([$serious])
        ->and(disciplineIds($ugyen, "{$list}?mine=1"))->toBe([$tashi])
        // Dawa sees her section's notes; the principal's note about Tashi is not hers to see.
        ->and(disciplineIds($dawa, $list))->toBe([$serious, $minor])
        ->and(disciplineIds($ugyen, "/api/v1/schools/{$a->id}/discipline/students/{$f->tashi}/notes"))->toBe([$tashi])
        ->and(disciplineIds($dawa, "/api/v1/schools/{$a->id}/discipline/students/{$f->tashi}/notes"))->toBe([]);
});

it('lets the author or the principal withdraw with a reason; the parent sees it withdrawn', function (): void {
    [$a] = twoSchools();
    $f = DisciplineFixture::make($a);
    $dawa = disciplineToken('dawa@example.com');
    $note = disciplineNoteId(disciplinePost($f, $dawa, $f->karma));
    $withdraw = "/api/v1/schools/{$a->id}/discipline/notes/{$note}/withdraw";

    // Sonam may not see Dawa's note on Karma: not found, as if it did not exist (M5). On Tashi, Sonam's own class,
    // Sonam sees Dawa's note but may not withdraw it.
    $sonam = disciplineToken('sonam@example.com');
    disciplineAs($sonam)->withHeader('Idempotency-Key', 'w0')->postJson($withdraw, ['reason' => 'No'])
        ->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    $onTashi = disciplineNoteId(disciplinePost($f, $dawa, $f->tashi));
    disciplineAs($sonam)->withHeader('Idempotency-Key', 'w0b')->postJson("/api/v1/schools/{$a->id}/discipline/notes/{$onTashi}/withdraw", ['reason' => 'No'])
        ->assertStatus(403)->assertJsonPath('code', 'discipline.not_yours');
    disciplineAs($dawa)->withHeader('Idempotency-Key', 'w1')->postJson($withdraw, [])->assertStatus(422);
    disciplineAs($dawa)->withHeader('Idempotency-Key', 'w2')->postJson($withdraw, ['reason' => 'Wrong child'])
        ->assertOk()->assertJsonPath('withdrawn', true)->assertJsonPath('withdraw_reason', 'Wrong child');

    $seen = disciplineAs(disciplineToken('pema@example.com'))->getJson("/api/v1/schools/{$a->id}/children/{$f->karma}/discipline-notes")->assertOk();
    expect($seen->json('data.0.withdrawn'))->toBeTrue()->and($seen->json('data.0.withdraw_reason'))->toBe('Wrong child');
});

it('refuses an edit route: none exists', function (): void {
    $edits = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (Illuminate\Routing\Route $route): bool => str_contains($route->uri(), 'discipline'))
        ->filter(fn (Illuminate\Routing\Route $route): bool => array_intersect($route->methods(), ['PUT', 'PATCH', 'DELETE']) !== []);

    expect($edits->all())->toBe([]);
});

it('keeps a note out of another school and away from another parent', function (): void {
    [$a, $b] = twoSchools();
    $f = DisciplineFixture::make($a);
    $note = disciplineNoteId(disciplinePost($f, disciplineToken('dawa@example.com'), $f->karma));

    // Kinley is Tashi's parent, not Karma's: Karma is not found to her, as on the leave routes (S230), and
    // nothing to acknowledge.
    $kinley = disciplineToken('kinley@example.com');
    disciplineAs($kinley)->getJson("/api/v1/schools/{$a->id}/children/{$f->karma}/discipline-notes")
        ->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    expect(disciplineIds($kinley, "/api/v1/schools/{$a->id}/children/{$f->tashi}/discipline-notes"))->toBe([]);
    disciplineAs($kinley)->withHeader('Idempotency-Key', 'x1')
        ->postJson("/api/v1/schools/{$a->id}/children/{$f->karma}/discipline-notes/{$note}/acknowledge")->assertNotFound();
    // Under her own child's path, Karma's note is still not hers.
    disciplineAs($kinley)->withHeader('Idempotency-Key', 'x2')
        ->postJson("/api/v1/schools/{$a->id}/children/{$f->tashi}/discipline-notes/{$note}/acknowledge")->assertNotFound();

    // The principal of another school, with the same note id: not found.
    $other = inSchool($b, function (): string {
        $staff = Staff::factory()->create(['email' => 'zangmo@example.com']);
        StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => Role::Principal]);

        return $staff->id;
    });
    expect($other)->toBeString();
    $zangmo = disciplineToken('zangmo@example.com');
    disciplineAs($zangmo)->withHeader('Idempotency-Key', 'z1')
        ->postJson("/api/v1/schools/{$b->id}/discipline/notes/{$note}/withdraw", ['reason' => 'Mine now'])->assertNotFound();
    expect(disciplineIds($zangmo, "/api/v1/schools/{$b->id}/discipline/notes"))->toBe([]);
});
