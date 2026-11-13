<?php

declare(strict_types=1);

use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\Jobs\PruneLoginCodes;
use App\Platform\Identity\Jobs\SendLoginCode;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Mail\LoginCodeMail;
use App\Platform\Identity\Models\LoginCode;
use App\Platform\Tenancy\Jobs\PlatformJob;
use App\Platform\Tenancy\Jobs\Queues;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

function loginCodes(): LoginCodeService
{
    return app(LoginCodeService::class);
}

function ident(string $raw): Identifier
{
    return Identifier::parse($raw) ?? throw new RuntimeException("Not an identifier: {$raw}");
}

beforeEach(function (): void {
    Mail::fake();
    fakeSmsInstall();
    loginCodes()->generateCodeUsing(fn (): string => '123456');
});

it('emails a code to an email identifier', function () {
    loginCodes()->request(ident('Pema@Example.com'), '10.0.0.1', known: true);

    Mail::assertSent(LoginCodeMail::class, fn (LoginCodeMail $mail) => $mail->hasTo('pema@example.com') && $mail->code === '123456');
    expect(fakeSms()->sent)->toBe([]);
});

it('texts a code to a phone identifier, in any phone format', function () {
    loginCodes()->request(ident('17 12 34 56'), '10.0.0.1', known: true);

    expect(fakeSms()->sent)->toBe([[
        'to' => '+97517123456',
        'message' => 'Your school app login code is 123456. It expires in 10 minutes.',
    ]]);
    Mail::assertNothingSent();
});

it('sends the code on the notifications queue as a platform job', function () {
    Queue::fake();

    loginCodes()->request(ident('17123456'), '10.0.0.1', known: true);

    Queue::assertPushedOn(Queues::NOTIFICATIONS, SendLoginCode::class);
    expect(new SendLoginCode(IdentifierType::Phone, '+97517123456', '123456'))
        ->toBeInstanceOf(PlatformJob::class);
});

it('does nothing for an unknown identifier', function () {
    loginCodes()->request(ident('17123456'), '10.0.0.1', known: false);
    loginCodes()->request(ident('nobody@example.com'), '10.0.0.1', known: false);

    expect(LoginCode::query()->count())->toBe(0)
        ->and(fakeSms()->sent)->toBe([]);
    Mail::assertNothingSent();
});

it('verifies the correct code once', function () {
    $id = ident('pema@example.com');
    loginCodes()->request($id, '10.0.0.1', known: true);

    expect(loginCodes()->verify($id, '123456'))->toBeTrue()
        ->and(loginCodes()->verify($id, '123456'))->toBeFalse();
});

it('rejects a code for a different identifier', function () {
    loginCodes()->request(ident('pema@example.com'), '10.0.0.1', known: true);

    expect(loginCodes()->verify(ident('other@example.com'), '123456'))->toBeFalse()
        ->and(loginCodes()->verify(ident('17123456'), '123456'))->toBeFalse();
});

it('rejects an expired code', function () {
    $id = ident('pema@example.com');
    loginCodes()->request($id, '10.0.0.1', known: true);

    Carbon::setTestNow(now()->addMinutes(11));

    expect(loginCodes()->verify($id, '123456'))->toBeFalse();
});

it('accepts a code just inside its ten minutes', function () {
    $id = ident('pema@example.com');
    loginCodes()->request($id, '10.0.0.1', known: true);

    Carbon::setTestNow(now()->addMinutes(9));

    expect(loginCodes()->verify($id, '123456'))->toBeTrue();
});

it('kills the code after 5 wrong attempts', function () {
    $id = ident('pema@example.com');
    loginCodes()->request($id, '10.0.0.1', known: true);

    foreach (range(1, 5) as $_) {
        expect(loginCodes()->verify($id, '000000'))->toBeFalse();
    }

    expect(LoginCode::query()->firstOrFail()->attempts)->toBe(5)
        ->and(loginCodes()->verify($id, '123456'))->toBeFalse();
});

it('still accepts the right code after 4 wrong attempts', function () {
    $id = ident('pema@example.com');
    loginCodes()->request($id, '10.0.0.1', known: true);

    foreach (range(1, 4) as $_) {
        loginCodes()->verify($id, '000000');
    }

    expect(loginCodes()->verify($id, '123456'))->toBeTrue();
});

it('invalidates the previous code when a new one is requested', function () {
    $id = ident('pema@example.com');
    loginCodes()->generateCodeUsing(fn (): string => '111111');
    loginCodes()->request($id, '10.0.0.1', known: true);
    loginCodes()->generateCodeUsing(fn (): string => '222222');
    loginCodes()->request($id, '10.0.0.1', known: true);

    expect(loginCodes()->verify($id, '111111'))->toBeFalse()
        ->and(loginCodes()->verify($id, '222222'))->toBeTrue();
});

it('stores only a hash of the code', function () {
    loginCodes()->request(ident('pema@example.com'), '10.0.0.1', known: true);

    $row = LoginCode::query()->firstOrFail();

    expect($row->code_hash)->not->toBe('123456')
        ->and(strlen($row->code_hash))->toBeGreaterThan(20)
        ->and($row->identifier_value)->toBe('pema@example.com');
});

it('generates six digit codes by default', function () {
    $service = app(LoginCodeService::class);
    $service->generateCodeUsing(null);

    $service->request(ident('pema@example.com'), '10.0.0.1', known: true);

    Mail::assertSent(LoginCodeMail::class, fn (LoginCodeMail $mail) => preg_match('/^\d{6}$/', $mail->code) === 1);
});

it('returns false when no code exists', function () {
    // verify() on an identifier with no code at all must simply be false, never throw.
    expect(loginCodes()->verify(ident('ghost@example.com'), '123456'))->toBeFalse();
});

it('refuses to hash with an empty app key', function () {
    config(['app.key' => '']);

    expect(fn () => loginCodes()->request(ident('pema@example.com'), '10.0.0.1', known: true))->toThrow(RuntimeException::class);
    expect(fn () => loginCodes()->verify(ident('pema@example.com'), '123456'))->toThrow(RuntimeException::class);
});

// The only delivery path in production: the database queue and a worker (the other tests run it inline).
it('delivers a code through the database queue and a worker, encrypted while it waits', function () {
    config(['queue.default' => 'database']);

    loginCodes()->request(ident('pema@example.com'), '10.0.0.1', known: true);

    Mail::assertNothingSent();
    expect(dbStrings('select queue from jobs'))->toBe([Queues::NOTIFICATIONS]);
    // ShouldBeEncrypted: neither the code nor the address is readable in the jobs table.
    $payload = dbStrings('select payload from jobs')[0];
    expect(str_contains($payload, '123456'))->toBeFalse()
        ->and(str_contains($payload, 'pema@example.com'))->toBeFalse();

    Artisan::call('queue:work', ['connection' => 'database', '--queue' => Queues::WORKER_LIST, '--once' => true, '--tries' => 1]);

    Mail::assertSent(LoginCodeMail::class, fn (LoginCodeMail $mail) => $mail->hasTo('pema@example.com') && $mail->code === '123456');
    expect(DB::table('jobs')->count())->toBe(0)->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('prunes login codes older than a day and keeps the rest', function () {
    $old = LoginCode::factory()->create(['created_at' => now()->subDay()->subMinute()]);
    $recent = LoginCode::factory()->create(['created_at' => now()->subHours(23)]);

    (new PruneLoginCodes)->handle();

    expect(LoginCode::query()->pluck('id')->all())->toBe([$recent->id])
        ->and(LoginCode::query()->whereKey($old->id)->exists())->toBeFalse();
});

it('schedules the login code pruning daily, as a platform job', function () {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => str_contains((string) $event->description, 'PruneLoginCodes'));

    expect($events)->toHaveCount(1)
        ->and($events->first()?->expression)->toBe('0 0 * * *')
        ->and(new PruneLoginCodes)->toBeInstanceOf(PlatformJob::class);
});
