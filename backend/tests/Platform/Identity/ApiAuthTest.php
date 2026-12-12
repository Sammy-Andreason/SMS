<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Mail\LoginCodeMail;
use App\Platform\Identity\Models\LoginCode;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use App\Platform\Tenancy\Models\School;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    Mail::fake();
    fakeSmsInstall();
    app(LoginCodeService::class)->generateCodeUsing(fn (): string => '123456');
});

/**
 * @param  TestResponse<Response>  $response
 * @return array<list<string|null>> keyed as HeaderBag::all() keys them (PHP makes a numeric header name an int key)
 */
function headersBesidesDate(TestResponse $response): array
{
    $headers = $response->headers->all();
    // Date is the clock; X-Request-Id is a fresh id per request. Neither depends on the identifier.
    unset($headers['date'], $headers['x-request-id']);
    ksort($headers);

    return $headers;
}

it('returns the same 202 body for known and unknown identifiers', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->create(['email' => 'known@example.com']));

    $known = http()->postJson('/api/v1/auth/request-code', ['identifier' => 'known@example.com'])->assertStatus(202);
    $unknown = http()->postJson('/api/v1/auth/request-code', ['identifier' => 'unknown@example.com'])->assertStatus(202);

    // Same status, body and headers (Date aside: it is the clock, not the identifier).
    expect($known->getStatusCode())->toBe($unknown->getStatusCode())
        ->and(headersBesidesDate($known))->toBe(headersBesidesDate($unknown));
    expect($known->getContent())->toBe($unknown->getContent())
        ->and($known->json())->toBe(['message' => __('auth.code_sent_if_exists')]);

    // Exactly one code, to the known address only (the after-response work ran once per request).
    Mail::assertSentCount(1);
    Mail::assertSent(LoginCodeMail::class, fn (LoginCodeMail $mail): bool => $mail->hasTo('known@example.com'));
    expect(LoginCode::query()->pluck('identifier_value')->all())->toBe(['known@example.com']);
});

it('sends no code to a contact known only at an inactive school, and one when an active school also has it', function (): void {
    [$open] = twoSchools();
    $closed = School::factory()->create(['is_active' => false]);
    inSchool($closed, function (): void {
        Guardian::factory()->create(['phone' => '+97517000031']);
        Guardian::factory()->create(['phone' => '+97517000032']);
    });
    inSchool($open, fn () => Guardian::factory()->create(['phone' => '+97517000032']));

    $inactiveOnly = http()->postJson('/api/v1/auth/request-code', ['identifier' => '17000031'])->assertStatus(202);
    $alsoActive = http()->postJson('/api/v1/auth/request-code', ['identifier' => '17000032'])->assertStatus(202);

    // The answer is the same; only what is sent differs.
    expect($inactiveOnly->getContent())->toBe($alsoActive->getContent());
    expect(array_column(fakeSms()->sent, 'to'))->toBe(['+97517000032']);
    expect(LoginCode::query()->pluck('identifier_value')->all())->toBe(['+97517000032']);
});

/** A user who has signed in once with this email, bound by a guardian record at the given school. */
function signedInOnceAt(School $school, string $email): User
{
    inSchool($school, fn () => Guardian::factory()->create(['email' => $email]));

    $id = Identifier::parse($email);
    assert($id !== null);

    return app(IdentityBinder::class)->onVerified($id);
}

it('sends no code to a verified identifier whose only school is now inactive', function (): void {
    [$a, $b] = twoSchools();
    signedInOnceAt($a, 'gone@example.com');
    signedInOnceAt($b, 'stays@example.com');
    $a->forceFill(['is_active' => false])->save();

    $gone = http()->postJson('/api/v1/auth/request-code', ['identifier' => 'gone@example.com'])->assertStatus(202);
    $stays = http()->postJson('/api/v1/auth/request-code', ['identifier' => 'stays@example.com'])->assertStatus(202);

    expect($gone->getContent())->toBe($stays->getContent())
        ->and(headersBesidesDate($gone))->toBe(headersBesidesDate($stays));
    Mail::assertSentCount(1);
    Mail::assertSent(LoginCodeMail::class, fn (LoginCodeMail $mail): bool => $mail->hasTo('stays@example.com'));
    expect(LoginCode::query()->pluck('identifier_value')->all())->toBe(['stays@example.com']);
});

it('sends a code to a verified identifier that is on no record, while its user still reaches an active school', function (): void {
    [$a] = twoSchools();
    // Bound through the email on a guardian record; the phone is the same person's, proven earlier, and is on no
    // school record. Only the user's reach (identity_schools_for_user) can make it known.
    $user = signedInOnceAt($a, 'bound@example.com');
    UserIdentifier::factory()->create(['user_id' => $user->id, 'type' => 'phone', 'value' => '+97517000041', 'verified_at' => now('UTC')]);
    expect($user->refresh()->is_platform_owner)->toBeFalse();

    http()->postJson('/api/v1/auth/request-code', ['identifier' => '17000041'])->assertStatus(202);

    expect(array_column(fakeSms()->sent, 'to'))->toBe(['+97517000041'])
        ->and(LoginCode::query()->pluck('identifier_value')->all())->toBe(['+97517000041']);

    // Once that school is inactive the user reaches nothing, and the same request sends nothing more.
    $a->forceFill(['is_active' => false])->save();
    http()->postJson('/api/v1/auth/request-code', ['identifier' => '17000041'])->assertStatus(202);

    expect(fakeSms()->sent)->toHaveCount(1)
        ->and(LoginCode::query()->count())->toBe(1);
});

it('still sends a code to a verified platform owner with no school', function (): void {
    $owner = User::factory()->platformOwner()->create();
    UserIdentifier::query()->create(['user_id' => $owner->id, 'type' => 'email', 'value' => 'owner@example.com', 'verified_at' => now('UTC')]);

    http()->postJson('/api/v1/auth/request-code', ['identifier' => 'owner@example.com'])->assertStatus(202);

    Mail::assertSent(LoginCodeMail::class, fn (LoginCodeMail $mail): bool => $mail->hasTo('owner@example.com'));
    expect(LoginCode::query()->pluck('identifier_value')->all())->toBe(['owner@example.com']);
});

it('decides known-ness and issues the code only after the response is sent', function (string $who): void {
    [$a] = twoSchools();
    match ($who) {
        'school contact' => inSchool($a, fn () => Guardian::factory()->create(['phone' => '+97517000001'])),
        'verified identifier' => UserIdentifier::factory()->create([
            'user_id' => User::factory()->platformOwner()->create()->id, 'type' => 'phone', 'value' => '+97517000001', 'verified_at' => now(),
        ]),
        // Not an owner: known only because the user is bound (by another contact) at an active school.
        'verified bound user' => UserIdentifier::factory()->create([
            'user_id' => signedInOnceAt($a, 'bound@example.com')->id, 'type' => 'phone', 'value' => '+97517000001', 'verified_at' => now(),
        ]),
        default => null,
    };

    $kernel = app(Kernel::class);
    $request = Request::create('/api/v1/auth/request-code', 'POST', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: (string) json_encode(['identifier' => '17000001']));

    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = $kernel->handle($request);
    $during = implode("\n", array_column(DB::getQueryLog(), 'query'));

    // The response is complete before any lookup or write about the identifier.
    expect($response->getStatusCode())->toBe(202)
        ->and($during)->not->toContain('identity_contact_known')
        ->and($during)->not->toContain('user_identifiers')
        ->and($during)->not->toContain('identity_schools_for_user')
        ->and($during)->not->toContain('login_codes')
        ->and(LoginCode::query()->count())->toBe(0)
        ->and(fakeSms()->sent)->toBe([]);

    $kernel->terminate($request, $response);

    $expected = $who === 'nobody' ? 0 : 1;
    expect(LoginCode::query()->count())->toBe($expected)
        ->and(fakeSms()->sent)->toHaveCount($expected);
})->with(['school contact', 'verified identifier', 'verified bound user', 'nobody']);

it('answers 422 validation.failed for an unparseable identifier', function (string $raw): void {
    http()->postJson('/api/v1/auth/request-code', ['identifier' => $raw])
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation.failed')
        ->assertJsonPath('errors.identifier.0', __('auth.identifier_invalid'));
})->with(['not an address', '12345', '+15551234567']);

it('returns 429 problem for both known and unknown identifiers once capped', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->create(['email' => 'known@example.com']));
    config(['identity.sends_per_15_min_per_identifier' => 3]);
    // Frozen, so both identifiers' windows open at the same second and Retry-After is comparable.
    Carbon::setTestNow('2026-11-13 08:00:00');

    $capped = [];
    foreach (['known@example.com', 'unknown@example.com'] as $identifier) {
        for ($i = 0; $i < 3; $i++) {
            http()->postJson('/api/v1/auth/request-code', ['identifier' => $identifier])->assertStatus(202);
        }

        $capped[$identifier] = http()->postJson('/api/v1/auth/request-code', ['identifier' => $identifier])
            ->assertStatus(429)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertHeader('Retry-After')
            ->assertJsonPath('code', 'auth.too_many_requests')
            ->assertJsonPath('detail', __('auth.too_many_requests'));
    }

    [$known, $unknown] = [$capped['known@example.com'], $capped['unknown@example.com']];
    expect($known->getStatusCode())->toBe($unknown->getStatusCode())
        ->and($known->getContent())->toBe($unknown->getContent())
        ->and($known->headers->get('Retry-After'))->toBe($unknown->headers->get('Retry-After'));

    // The capped request sent nothing more.
    Mail::assertSentCount(3);
});

it('issues a token for a correct code and binds matching records', function (): void {
    [$a] = twoSchools();
    $guardian = inSchool($a, fn () => Guardian::factory()->create(['name' => 'Pema Wangmo', 'email' => 'pema@example.com']));
    $device = (string) Str::uuid();

    http()->postJson('/api/v1/auth/request-code', ['identifier' => 'Pema@Example.com'])->assertStatus(202);
    $response = http()->postJson('/api/v1/auth/verify-code', [
        'identifier' => 'pema@example.com', 'code' => '123456', 'device_id' => $device, 'device_name' => 'Pixel 8',
    ])->assertOk();

    $user = User::query()->sole();
    expect($response->json())->toBe(['token' => $response->json('token'), 'user' => ['id' => $user->id, 'display_name' => 'Pema Wangmo']]);

    $plain = $response->json('token');
    $token = PersonalAccessToken::findToken(is_string($plain) ? $plain : '');
    expect($token)->not->toBeNull()
        ->and($token?->name)->toBe($device)
        ->and($token?->abilities)->toBe([])
        ->and($token?->tokenable_id)->toBe($user->id);

    expect(bindingsIn($a))->toBe([['user_id' => $user->id, 'kind' => 'guardian', 'subject_id' => $guardian->id, 'matched_on' => 'email']]);
    expect(dbSchoolSetting())->toBe('');

    // Signing in again on the same device replaces that device's token instead of adding one.
    $again = apiSignIn('pema@example.com', $device);
    expect(PersonalAccessToken::query()->count())->toBe(1)
        ->and(PersonalAccessToken::findToken($again)?->name)->toBe($device);
});

it('returns 422 auth.invalid_code for a wrong code', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->create(['email' => 'pema@example.com']));
    $body = fn (string $identifier, string $code): array => ['identifier' => $identifier, 'code' => $code, 'device_id' => (string) Str::uuid(), 'device_name' => 'Pixel'];

    http()->postJson('/api/v1/auth/request-code', ['identifier' => 'pema@example.com'])->assertStatus(202);

    $wrong = http()->postJson('/api/v1/auth/verify-code', $body('pema@example.com', '000000'))->assertStatus(422);
    // No code was ever issued for this one: the same answer.
    $none = http()->postJson('/api/v1/auth/verify-code', $body('nobody@example.com', '000000'))->assertStatus(422);

    expect($wrong->json())->toBe($none->json())
        ->and($wrong->json('code'))->toBe('auth.invalid_code')
        ->and($wrong->json('detail'))->toBe(__('auth.invalid_code'));
    expect(User::query()->count())->toBe(0)->and(PersonalAccessToken::query()->count())->toBe(0);
});

/**
 * verify-code from a given client address.
 *
 * @return TestResponse<Response>
 */
function verifyFrom(string $ip, string $identifier, string $code): TestResponse
{
    return http()->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/v1/auth/verify-code', [
        'identifier' => $identifier, 'code' => $code, 'device_id' => (string) Str::uuid(), 'device_name' => 'Pixel',
    ]);
}

it('locks one address out of verifying an identifier after 10 attempts in 15 minutes, known or not', function (): void {
    foreach (['pema@example.com', 'nobody@example.com'] as $identifier) {
        for ($i = 0; $i < 10; $i++) {
            verifyFrom('203.0.113.9', $identifier, '999999')->assertStatus(422);
        }

        verifyFrom('203.0.113.9', $identifier, '999999')
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('code', 'auth.too_many_requests');
    }

    // The same address and another identifier: unaffected.
    verifyFrom('203.0.113.9', 'else@example.com', '1')->assertStatus(422);
});

// Final review I5: the lockout used to be per identifier alone, so anyone who knew a parent's number could keep
// them out of the app from anywhere. It is now per identifier and address.
it('does not lock the real owner out when someone else hammers verify-code for their identifier', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->create(['phone' => '+97517000051']));

    for ($i = 0; $i < 25; $i++) {
        verifyFrom('203.0.113.9', '17000051', '999999');
    }
    verifyFrom('203.0.113.9', '17000051', '999999')->assertStatus(429);

    // The owner, from their own address, asks for a code and signs in with it.
    http()->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->postJson('/api/v1/auth/request-code', ['identifier' => '17000051'])->assertStatus(202);
    verifyFrom('198.51.100.7', '17000051', '123456')->assertOk()->assertJsonStructure(['token']);

    // The attacker's own lockout holds even for the right code.
    http()->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->postJson('/api/v1/auth/request-code', ['identifier' => '17000051'])->assertStatus(202);
    verifyFrom('203.0.113.9', '17000051', '123456')->assertStatus(429);
});

it('caps verify attempts per address at 30 in 15 minutes, across identifiers', function (): void {
    for ($i = 0; $i < 30; $i++) {
        verifyFrom('203.0.113.9', "guess{$i}@example.com", '999999')->assertStatus(422);
    }

    verifyFrom('203.0.113.9', 'guess30@example.com', '999999')
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertJsonPath('code', 'auth.too_many_requests');
    // Another address is unaffected.
    verifyFrom('198.51.100.7', 'guess30@example.com', '999999')->assertStatus(422);

    Carbon::setTestNow(now()->addMinutes(16));
    verifyFrom('203.0.113.9', 'guess31@example.com', '999999')->assertStatus(422);
});

it('still bounds guessing without an identifier-wide lockout: 5 wrong guesses kill a code, from any addresses', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->create(['phone' => '+97517000052']));
    http()->postJson('/api/v1/auth/request-code', ['identifier' => '17000052'])->assertStatus(202);

    // Five different addresses, one wrong guess each: under every per-address cap.
    for ($i = 1; $i <= 5; $i++) {
        verifyFrom("203.0.113.{$i}", '17000052', '999999')->assertStatus(422);
    }

    // The code is dead, so even the right one from a fresh address is refused.
    verifyFrom('203.0.113.99', '17000052', '123456')->assertStatus(422)->assertJsonPath('code', 'auth.invalid_code');
});

it('validates the verify-code body', function (): void {
    http()->postJson('/api/v1/auth/verify-code', ['identifier' => 'junk', 'code' => '', 'device_id' => 'nope', 'device_name' => str_repeat('x', 101)])
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation.failed')
        ->assertJsonStructure(['errors' => ['identifier', 'code', 'device_id', 'device_name']]);
});

it('logs out by revoking the current token', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => Guardian::factory()->create(['email' => 'pema@example.com']));
    $phone = apiSignIn('pema@example.com', (string) Str::uuid());
    $tablet = apiSignIn('pema@example.com', (string) Str::uuid());
    expect(PersonalAccessToken::query()->count())->toBe(2);

    http()->withToken($phone)->postJson('/api/v1/auth/logout')->assertNoContent();

    expect(PersonalAccessToken::findToken($phone))->toBeNull()
        ->and(PersonalAccessToken::findToken($tablet))->not->toBeNull();

    // The guard caches the user between requests in one test; forget it so the token is checked again.
    Auth::forgetGuards();
    http()->withToken($phone)->postJson('/api/v1/auth/logout')->assertStatus(401)->assertJsonPath('code', 'auth.unauthenticated');
});
