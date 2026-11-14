<?php

declare(strict_types=1);

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Jobs\SendFirstSignInNotice;
use App\Platform\Identity\Jobs\SendNewDeviceNotice;
use App\Platform\Identity\KnownBrowsers;
use App\Platform\Identity\Livewire\OtpLogin;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Models\LoginCode;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LivewireHttp;

beforeEach(function (): void {
    Mail::fake();
    fakeSmsInstall();
    app(LoginCodeService::class)->generateCodeUsing(fn (): string => '123456');
});

/** A staff record (with $role) carrying $email in $school. */
function staffIn(School $school, string $email, Role $role = Role::SchoolAdmin, string $name = 'Staff Member'): Staff
{
    return inSchool($school, function () use ($email, $role, $name): Staff {
        $staff = Staff::factory()->create(['email' => $email, 'name' => $name]);
        StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => $role]);

        return $staff;
    });
}

/**
 * Both steps of the web sign-in: ask for a code, let the request finish (the code is issued after the response),
 * then enter it.
 *
 * @param  array<string, mixed>  $params
 * @return Testable<OtpLogin>
 */
function webSignIn(string $identifier, array $params = [], string $code = '123456'): Testable
{
    $login = Livewire::test(OtpLogin::class, $params)->set('identifier', $identifier)->call('requestCode');
    app()->terminate();

    return $login->call('verify', $code);
}

it('signs a staff member in with a code and lands in their only school', function (): void {
    [$a] = twoSchools();
    staffIn($a, 'only@example.com');

    $login = webSignIn('only@example.com');
    $login->assertHasNoErrors();
    $login->assertRedirect("/s/{$a->slug}");

    $user = Auth::guard('web')->user();
    expect($user)->toBeInstanceOf(User::class)
        ->and($user?->identifiers()->value('value'))->toBe('only@example.com')
        // The verify went through the shared sign-in path: the binding was made, and the code is spent.
        ->and(bindingsIn($a))->toHaveCount(1)
        ->and(LoginCode::query()->whereNull('used_at')->count())->toBe(0);
    $login->assertSet('codeSent', true);
});

it('lands in the school whose /s/{slug}/login was used', function (): void {
    [$a, $b] = twoSchools();
    staffIn($a, 'two@example.com');
    staffIn($b, 'two@example.com');

    // The school's own login page shows only that school.
    Livewire::test(OtpLogin::class, ['schoolSlug' => $b->slug])->assertSee($b->name)->assertDontSee($a->name);

    webSignIn('two@example.com', ['schoolSlug' => $b->slug])->assertRedirect("/s/{$b->slug}");

    // Opened from a school where they are not staff, they fall back to the chooser.
    $c = School::factory()->create();
    Auth::guard('web')->logout();
    webSignIn('two@example.com', ['schoolSlug' => $c->slug])->assertRedirect('/schools');
});

it('shows the chooser for a user with staff roles in two schools', function (): void {
    [$a, $b] = twoSchools();
    $parentOnly = School::factory()->create(['name' => 'Parent Only School']);
    $archived = School::factory()->create(['name' => 'Archived Staff School']);
    staffIn($a, 'chooser@example.com');
    staffIn($b, 'chooser@example.com', Role::Facilitator);
    inSchool($parentOnly, fn () => Guardian::factory()->create(['email' => 'chooser@example.com']));
    $gone = staffIn($archived, 'chooser@example.com');
    inSchool($archived, fn () => $gone->forceFill(['archived_at' => now()])->save());

    webSignIn('chooser@example.com')->assertRedirect('/schools');

    $user = Auth::guard('web')->user();
    expect($user)->toBeInstanceOf(User::class);
    http()->actingAs($user ?? throw new LogicException('not signed in'));

    http()->get('/schools')->assertOk()
        ->assertSee($a->name)->assertSee($b->name)
        ->assertSee("/s/{$a->slug}")->assertSee("/s/{$b->slug}")
        // Only schools where the user is staff: a guardian binding or an archived staff record is not.
        ->assertDontSee('Parent Only School')->assertDontSee('Archived Staff School');
});

it('sends a platform owner to /owner and a parent-only user to /not-linked', function (): void {
    [$a] = twoSchools();
    $owner = User::factory()->create(['is_platform_owner' => true]);
    UserIdentifier::query()->create(['user_id' => $owner->id, 'type' => 'email', 'value' => 'owner@example.com', 'verified_at' => now('UTC')]);
    inSchool($a, fn () => Guardian::factory()->create(['email' => 'parent@example.com']));

    webSignIn('owner@example.com')->assertRedirect('/owner');
    expect(Auth::guard('web')->id())->toBe($owner->id);

    Auth::guard('web')->logout();
    webSignIn('parent@example.com')->assertRedirect('/not-linked');

    $parent = Auth::guard('web')->user();
    http()->actingAs($parent ?? throw new LogicException('not signed in'));
    http()->get('/not-linked')->assertOk()->assertSee(__('identity.web.not_linked_body'));
});

it('shows the same message for known and unknown identifiers', function (): void {
    [$a] = twoSchools();
    staffIn($a, 'known@example.com');

    $render = function (string $identifier): string {
        $login = Livewire::test(OtpLogin::class)->set('identifier', $identifier)->call('requestCode');
        $login->assertHasNoErrors();
        $login->assertSet('codeSent', true)->assertSee(__('auth.code_sent_if_exists'));

        // The page with the per-render ids and the typed address taken out.
        $html = (string) preg_replace('/wire:(snapshot|id|effects)="[^"]*"/', '', $login->html());

        return str_replace($identifier, '{identifier}', $html);
    };

    expect($render('known@example.com'))->toBe($render('nobody@example.com'));

    // Each Livewire::test call is a real request through the kernel, so its terminating work (deciding whether to
    // send, after the response) has run: only the known identifier got a code.
    expect(LoginCode::query()->pluck('identifier_value')->all())->toBe(['known@example.com']);
});

it('shows the same throttling message for known and unknown identifiers', function (): void {
    [$a] = twoSchools();
    staffIn($a, 'busy@example.com');
    config(['identity.sends_per_15_min_per_identifier' => 1]);

    $errors = [];
    foreach (['busy@example.com', 'idle@example.com'] as $identifier) {
        $login = Livewire::test(OtpLogin::class)->set('identifier', $identifier);
        $login->call('requestCode')->assertHasNoErrors();
        $login->call('requestCode')->assertHasErrors('identifier');
        $errors[] = livewireErrors($login)->first('identifier');
    }

    expect($errors[0])->toBe(__('auth.too_many_requests'))->and($errors[1])->toBe($errors[0]);
});

it('refuses a wrong code without signing anyone in, and caps verify attempts', function (): void {
    [$a] = twoSchools();
    staffIn($a, 'wrong@example.com');

    $wrong = webSignIn('wrong@example.com', code: '000000');
    $wrong->assertHasErrors(['code']);
    $wrong->assertNoRedirect();
    expect(Auth::guard('web')->check())->toBeFalse();

    // The verify counter of the API path (10 per identifier and address in 15 minutes) applies here too.
    $login = Livewire::test(OtpLogin::class)->set('identifier', 'wrong@example.com')->set('codeSent', true);
    for ($i = 0; $i < 9; $i++) {
        $login->call('verify', '000000');
    }
    expect(livewireErrors($login->call('verify', '123456'))->first('code'))->toBe(__('auth.too_many_requests'));
    expect(Auth::guard('web')->check())->toBeFalse();
});

it('never keeps the code in component state, the URL or flashed input', function (): void {
    [$a] = twoSchools();
    staffIn($a, 'secret@example.com');

    $login = Livewire::test(OtpLogin::class)->set('identifier', 'secret@example.com')->call('requestCode')->call('verify', '987654');

    $snapshot = $login->__get('snapshot');
    $data = is_array($snapshot) && is_array($snapshot['data'] ?? null) ? $snapshot['data'] : [];
    expect(json_encode($snapshot))->not->toContain('987654')
        ->and(array_keys($data))->toContain('identifier');
    expect(array_keys($data))->not->toContain('code');

    // A failed validation never flashes a code or a CID back into the session.
    Route::post('/_test/flash', fn () => throw ValidationException::withMessages(['other' => 'no']))->middleware('web');
    http()->from('/login')->post('/_test/flash', ['code' => '123456', 'cid' => '11111111111', 'other' => 'kept'])->assertRedirect('/login');
    expect(session('_old_input'))->toBe(['other' => 'kept']);
});

it('remembers the browser, so a second sign-in from it sends no new-device notice', function (): void {
    Queue::fake();
    [$a] = twoSchools();
    staffIn($a, 'browser@example.com');

    webSignIn('browser@example.com');
    Queue::assertPushed(SendFirstSignInNotice::class, 1);
    Queue::assertNotPushed(SendNewDeviceNotice::class);
    // Livewire::test runs no middleware, so the cookie stays queued (unencrypted, as EncryptCookies would read it).
    $cookie = Cookie::queued(KnownBrowsers::COOKIE)?->getValue();
    expect($cookie)->toBeString();
    expect((string) $cookie)->not->toContain('browser@example.com');

    // Same browser (its cookie comes back): no notice.
    Auth::guard('web')->logout();
    livewireWithCookies([KnownBrowsers::COOKIE => (string) $cookie], OtpLogin::class)
        ->set('identifier', 'browser@example.com')->call('requestCode');
    livewireWithCookies([KnownBrowsers::COOKIE => (string) $cookie], OtpLogin::class)
        ->set('identifier', 'browser@example.com')->call('verify', '123456')->assertRedirect("/s/{$a->slug}");
    Queue::assertNotPushed(SendNewDeviceNotice::class);

    // Another browser (a cookie that knows nobody): the new-device notice of the API path.
    Auth::guard('web')->logout();
    livewireWithCookies([KnownBrowsers::COOKIE => '[]'], OtpLogin::class)
        ->set('identifier', 'browser@example.com')->call('requestCode');
    livewireWithCookies([KnownBrowsers::COOKIE => '[]'], OtpLogin::class)
        ->set('identifier', 'browser@example.com')->call('verify', '123456');
    Queue::assertPushed(SendNewDeviceNotice::class, 1);
    Queue::assertPushed(SendFirstSignInNotice::class, 1);
});

it('signs in over real HTTP, with every middleware, and keeps the browser in an encrypted cookie', function (): void {
    Queue::fake();
    [$a] = twoSchools();
    staffIn($a, 'http@example.com');

    // Both steps as the browser sends them: the page, then update requests through the web middleware group.
    $signIn = function (?string $browserCookie): TestResponse {
        if ($browserCookie !== null) {
            http()->withCookie(KnownBrowsers::COOKIE, $browserCookie);
        }
        $snapshot = LivewireHttp::snapshot(http()->get('/login'));
        $sent = LivewireHttp::call($snapshot, 'requestCode', updates: ['identifier' => 'http@example.com'])->assertOk();

        return LivewireHttp::call(LivewireHttp::nextSnapshot($sent), 'verify', ['123456'])->assertOk();
    };

    // The session a guest got before signing in is not the one they are signed in under (session fixation). The
    // test client keeps no cookie jar, so the browser's session cookie is sent back by hand (encrypted, as
    // EncryptCookies expects); without it every request would get a new id and this could not fail.
    http()->get('/login')->assertOk();
    $guestSession = session()->getId();
    expect($guestSession)->not->toBe('');
    http()->withCookie(Config::string('session.cookie'), $guestSession);
    // Control: a guest request with the cookie stays in the guest's session.
    http()->get('/login')->assertOk();
    expect(session()->getId())->toBe($guestSession);

    $first = $signIn(null);
    expect(session()->getId())->not->toBe($guestSession);
    expect($first->json('components.0.effects.redirect'))->toBe(url("/s/{$a->slug}"))
        ->and(Auth::guard('web')->id())->not->toBeNull();
    // The cookie leaves encrypted (EncryptCookies); decrypted, it names the user and no contact.
    $cookie = $first->getCookie(KnownBrowsers::COOKIE, decrypt: true)?->getValue();
    expect($cookie)->toBeString();
    expect((string) $cookie)->toContain((string) Auth::guard('web')->id());
    expect((string) $cookie)->not->toContain('http@example.com');
    expect($first->getCookie(KnownBrowsers::COOKIE, decrypt: false)?->getValue())->not->toBe($cookie);
    http()->get("/s/{$a->slug}")->assertOk();
    Queue::assertPushed(SendFirstSignInNotice::class, 1);

    // The same browser signs in again (its encrypted cookie comes back): no new-device notice.
    Auth::guard('web')->logout();
    $signIn((string) $cookie);
    Queue::assertNotPushed(SendNewDeviceNotice::class);

    // A browser without the cookie: the new-device notice.
    Auth::guard('web')->logout();
    http()->withCookie(KnownBrowsers::COOKIE, '[]');
    $signIn(null);
    Queue::assertPushed(SendNewDeviceNotice::class, 1);
});

it('signs out with POST /logout and ends the session', function (): void {
    [$a] = twoSchools();
    $user = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    http()->actingAs($user);

    http()->get('/logout')->assertStatus(405);

    // A session with something in it, as a signed-in browser has.
    http()->get("/s/{$a->slug}")->assertOk();
    session()->put('kept', 'until sign-out');
    $session = session()->getId();
    $token = session()->token();
    // The browser sends its session cookie back (the test client keeps none), so a new id after sign-out is the
    // sign-out's doing. Control: a request with it stays in the same session.
    http()->withCookie(Config::string('session.cookie'), $session);
    http()->get("/s/{$a->slug}")->assertOk();
    expect(session()->getId())->toBe($session);

    http()->post('/logout')->assertRedirect('/login');
    expect(Auth::guard('web')->check())->toBeFalse()
        // The old session is gone: a new id, a new CSRF token, and nothing carried over.
        ->and(session()->getId())->not->toBe($session)
        ->and(session()->token())->not->toBe($token)
        ->and(session()->has('kept'))->toBeFalse();
    http()->get("/s/{$a->slug}")->assertRedirect('/login');
});

it('renders the sign-in pages with the school\'s own name only on its own page', function (): void {
    [$a] = twoSchools();

    http()->get('/login')->assertOk()->assertSee(__('identity.web.sign_in_title'))->assertDontSee($a->name);
    http()->get("/s/{$a->slug}/login")->assertOk()->assertSee($a->name);
    http()->get('/s/no-such-school/login')->assertNotFound();
});

it('keeps the school\'s id out of its public sign-in page and the component snapshot', function (): void {
    [$a] = twoSchools();

    $page = http()->get("/s/{$a->slug}/login")->assertOk();

    expect((string) $page->getContent())->not->toContain($a->id)
        ->and(LivewireHttp::snapshot($page))->not->toContain($a->id);
});
