<?php

declare(strict_types=1);

use App\Platform\Authorization\Role;
use App\Platform\Http\Idempotency\IdempotencyKey;
use App\Platform\Http\Idempotency\PruneIdempotencyKeys;
use App\Platform\Identity\Models\User;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\Fixtures\Http\FixtureStampController;
use Tests\Fixtures\Models\FixtureParent;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;

beforeEach(function (): void {
    Fixtures::enableIdempotency();
});

/**
 * POSTs the fixture stamp in a school, with the key as the Idempotency-Key header (none when null).
 *
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function stamp(string $schoolId, ?string $key, array $body = ['name' => 'Stamp']): TestResponse
{
    return http()->postJson("/api/v1/schools/{$schoolId}/fixture/stamp", $body, $key === null ? [] : ['Idempotency-Key' => $key]);
}

it('refuses a state-changing POST without Idempotency-Key with request.idempotency_key_missing', function (): void {
    [$a] = twoSchools();
    Sanctum::actingAs(ActsInSchool::userWithRole($a, Role::SchoolAdmin));

    foreach ([null, '', str_repeat('k', 101), 'has space', "caf\u{e9}"] as $key) {
        stamp($a->id, $key)
            ->assertStatus(400)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('code', 'request.idempotency_key_missing')
            ->assertJsonPath('detail', __('request.idempotency_key_missing'));
    }
    expect(__('request.idempotency_key_missing'))->not->toBe('request.idempotency_key_missing');

    // A key of 100 visible characters is fine.
    stamp($a->id, str_repeat('k', 100))->assertCreated();

    // The permission answers first: a role without it is refused 403 whether or not it sent a key.
    Sanctum::actingAs(ActsInSchool::userWithRole($a, Role::Principal));
    stamp($a->id, null)->assertForbidden();
    stamp($a->id, (string) Str::uuid7())->assertForbidden();
    expect(inSchool($a, fn (): int => IdempotencyKey::query()->count()))->toBe(1);
});

it('replays the stored response for the same key and body, and does the work once', function (): void {
    [$a] = twoSchools();
    Sanctum::actingAs(ActsInSchool::userWithRole($a, Role::SchoolAdmin));
    $key = (string) Str::uuid7();

    $first = stamp($a->id, $key)->assertCreated()->assertHeaderMissing('Idempotent-Replay');
    $replay = stamp($a->id, $key)->assertCreated()->assertHeader('Idempotent-Replay', 'true')
        ->assertHeader('Content-Type', 'application/json');

    expect($replay->getContent())->toBe($first->getContent())
        ->and(inSchool($a, fn (): int => FixtureParent::query()->count()))->toBe(1);

    // A 4xx is stored and replayed too, as the problem it was.
    $bad = (string) Str::uuid7();
    stamp($a->id, $bad, ['name' => ''])->assertStatus(422);
    stamp($a->id, $bad, ['name' => ''])->assertStatus(422)->assertHeader('Idempotent-Replay', 'true')
        ->assertHeader('Content-Type', 'application/problem+json')->assertJsonPath('code', 'validation.failed');

    // Key order in the body does not change the request.
    $ordered = (string) Str::uuid7();
    stamp($a->id, $ordered, ['name' => 'X', 'note' => 'n'])->assertCreated();
    stamp($a->id, $ordered, ['note' => 'n', 'name' => 'X'])->assertCreated()->assertHeader('Idempotent-Replay', 'true');
});

it('answers 409 request.idempotency_key_reused for the same key with a different body', function (): void {
    [$a] = twoSchools();
    Sanctum::actingAs(ActsInSchool::userWithRole($a, Role::SchoolAdmin));
    $key = (string) Str::uuid7();

    stamp($a->id, $key, ['name' => 'First'])->assertCreated();
    stamp($a->id, $key, ['name' => 'Second'])
        ->assertStatus(409)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'request.idempotency_key_reused');

    expect(__('request.idempotency_key_reused'))->not->toBe('request.idempotency_key_reused')
        ->and(inSchool($a, fn (): array => FixtureParent::query()->pluck('name')->all()))->toBe(['First']);
});

it('keeps keys of two users and two schools apart', function (): void {
    [$a, $b] = twoSchools();
    $email = 'both'.Str::lower(Str::random(8)).'@example.com';
    $one = ActsInSchool::userWithRole($a, Role::SchoolAdmin, $email);
    expect(ActsInSchool::userWithRole($b, Role::SchoolAdmin, $email)->id)->toBe($one->id);
    $two = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $key = 'shared-key';

    Sanctum::actingAs($one);
    $mine = stamp($a->id, $key)->assertCreated()->json('data.id');
    $otherSchool = stamp($b->id, $key)->assertCreated()->assertHeaderMissing('Idempotent-Replay')->json('data.id');

    Sanctum::actingAs($two);
    $theirs = stamp($a->id, $key)->assertCreated()->assertHeaderMissing('Idempotent-Replay')->json('data.id');

    $ids = array_filter([$mine, $otherSchool, $theirs], is_string(...));
    expect(array_unique($ids))->toHaveCount(3)
        ->and(inSchool($a, fn (): int => IdempotencyKey::query()->count()))->toBe(2)
        ->and(inSchool($b, fn (): int => IdempotencyKey::query()->count()))->toBe(1);
});

it('does not store a 5xx, so a retry runs again', function (): void {
    [$a] = twoSchools();
    Sanctum::actingAs(ActsInSchool::userWithRole($a, Role::SchoolAdmin));
    $key = (string) Str::uuid7();

    app()->instance(FixtureStampController::FAIL, true);
    stamp($a->id, $key)->assertStatus(500);
    expect(inSchool($a, fn (): int => IdempotencyKey::query()->count()))->toBe(0)
        ->and(inSchool($a, fn (): int => FixtureParent::query()->count()))->toBe(0);

    app()->forgetInstance(FixtureStampController::FAIL);
    stamp($a->id, $key)->assertCreated()->assertHeaderMissing('Idempotent-Replay');
    expect(inSchool($a, fn (): int => FixtureParent::query()->count()))->toBe(1);
});

it('prunes expired keys', function (): void {
    [$a, $b] = twoSchools();
    $user = User::factory()->create();
    $expired = inSchool($a, fn (): IdempotencyKey => IdempotencyKey::factory()->create(['user_id' => $user->id, 'expires_at' => now()->subMinute()]));
    $live = inSchool($a, fn (): IdempotencyKey => IdempotencyKey::factory()->create(['user_id' => $user->id, 'expires_at' => now()->addHour()]));

    inSchool($a, fn () => (new PruneIdempotencyKeys)->handle());
    expect(inSchool($a, fn (): array => IdempotencyKey::query()->pluck('id')->all()))->toBe([$live->id])
        ->and($expired->id)->not->toBe($live->id);

    // Scheduled daily: one job per active school.
    Queue::fake();
    $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => $event->description === PruneIdempotencyKeys::SCHEDULE);
    expect($event)->toBeInstanceOf(CallbackEvent::class)
        ->and($event?->expression)->toBe('0 0 * * *');
    $event?->run(app());
    $schools = Queue::pushed(PruneIdempotencyKeys::class)->map(fn (mixed $job): string => $job instanceof PruneIdempotencyKeys ? $job->schoolId : '')->all();
    expect($schools)->toContain($a->id, $b->id);
});
