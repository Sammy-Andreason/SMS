<?php

declare(strict_types=1);

use App\Platform\Identity\Identifier;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Mail\LoginCodeMail;
use App\Platform\Identity\OtpLimiter;
use App\Platform\Identity\TooManyCodeRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

function otpId(string $raw): Identifier
{
    return Identifier::parse($raw) ?? throw new RuntimeException("Not an identifier: {$raw}");
}

beforeEach(function (): void {
    Mail::fake();
    fakeSmsInstall();
});

it('throttles the 4th request for one identifier within 15 minutes, known or unknown', function (bool $known, string $raw) {
    $service = app(LoginCodeService::class);

    foreach (range(1, 3) as $_) {
        $service->request(otpId($raw), '10.0.0.1', $known);
    }

    expect(fn () => $service->request(otpId($raw), '10.0.0.1', $known))->toThrow(TooManyCodeRequests::class);
})->with([
    'known email' => [true, 'pema@example.com'],
    'unknown email' => [false, 'pema@example.com'],
    'known phone' => [true, '17123456'],
    'unknown phone' => [false, '17123456'],
]);

it('lets the 15 minute window pass', function () {
    $limiter = app(OtpLimiter::class);
    $id = otpId('pema@example.com');

    foreach (range(1, 3) as $_) {
        $limiter->hit($id, '10.0.0.1');
    }
    Carbon::setTestNow(now()->addMinutes(16));

    $limiter->hit($id, '10.0.0.1');
    expect(RateLimiter::attempts('otp:id:email:'.hash('sha256', 'pema@example.com').':15m'))->toBe(1);
});

it('caps requests per identifier per day', function () {
    config(['identity.sends_per_15_min_per_identifier' => 1000]);
    $limiter = app(OtpLimiter::class);
    $id = otpId('pema@example.com');

    foreach (range(1, 10) as $_) {
        $limiter->hit($id, '10.0.0.1');
    }

    expect(fn () => $limiter->hit($id, '10.0.0.1'))->toThrow(TooManyCodeRequests::class);

    Carbon::setTestNow(now()->addHours(25));
    $limiter->hit($id, '10.0.0.1');
});

it('caps requests per IP per 15 minutes and per day', function () {
    $limiter = app(OtpLimiter::class);

    foreach (range(1, 20) as $n) {
        $limiter->hit(otpId("user{$n}@example.com"), '10.0.0.9');
    }

    expect(fn () => $limiter->hit(otpId('another@example.com'), '10.0.0.9'))->toThrow(TooManyCodeRequests::class);
    // A different address is unaffected.
    $limiter->hit(otpId('another@example.com'), '10.0.0.10');

    // The daily cap, with the 15 minute cap out of the way.
    RateLimiter::clear('otp:ip:10.0.0.8:15m');
    config(['identity.sends_per_15_min_per_ip' => 1000]);
    foreach (range(1, 100) as $n) {
        $limiter->hit(otpId("day{$n}@example.com"), '10.0.0.8');
    }

    expect(fn () => $limiter->hit(otpId('late@example.com'), '10.0.0.8'))->toThrow(TooManyCodeRequests::class);
});

it('counts a request before anything else, so unknown identifiers hit the cap exactly like known ones', function () {
    $known = app(LoginCodeService::class);
    $thrownAt = [];

    foreach ([true, false] as $isKnown) {
        $raw = $isKnown ? 'known@example.com' : 'unknown@example.com';
        foreach (range(1, 6) as $n) {
            try {
                $known->request(otpId($raw), '10.1.1.'.(int) $isKnown, $isKnown);
            } catch (TooManyCodeRequests) {
                $thrownAt[(int) $isKnown] = $n;
                break;
            }
        }
    }

    expect($thrownAt)->toBe([1 => 4, 0 => 4]);
});

it('stops SMS codes but not email codes when the daily SMS budget is spent', function () {
    config(['identity.sms_otp_daily_budget' => 1]);
    $log = Log::spy();
    $service = app(LoginCodeService::class);
    $service->generateCodeUsing(fn (): string => '123456');

    $service->request(otpId('17123456'), '10.0.0.1', true);
    $service->request(otpId('17123457'), '10.0.0.2', true);
    $service->request(otpId('pema@example.com'), '10.0.0.3', true);

    expect(fakeSms()->sent)->toHaveCount(1)
        ->and(fakeSms()->sent[0]['to'])->toBe('+97517123456');
    Mail::assertSent(LoginCodeMail::class, 1);
    $log->shouldHaveReceived('warning')->with('OTP SMS not sent: the daily SMS budget is spent.')->once();
});

it('logs critical once per day when the SMS budget alarm ratio is crossed', function () {
    config(['identity.sms_otp_daily_budget' => 10, 'identity.sms_otp_budget_alarm_ratio' => 0.8]);
    $log = Log::spy();
    $limiter = app(OtpLimiter::class);

    $results = [];
    foreach (range(1, 12) as $_) {
        $results[] = $limiter->takeSmsSlot();
    }

    expect($results)->toBe([...array_fill(0, 10, true), false, false]);
    $log->shouldHaveReceived('critical')->once();

    // The next UTC day starts a fresh budget and may alarm again.
    Carbon::setTestNow(now()->addHours(25));
    foreach (range(1, 8) as $_) {
        expect($limiter->takeSmsSlot())->toBeTrue();
    }
    $log->shouldHaveReceived('critical')->twice();
});

it('fits the longest allowed identifier in the database cache store', function () {
    // Prefix as long as a generous APP_NAME-derived one (and the parallel-test suffix).
    config(['cache.prefix' => str_repeat('p', 50)]);
    $limiter = new OtpLimiter(new Illuminate\Cache\RateLimiter(Cache::store('database')));
    $email = str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 61);
    $id = otpId($email);

    expect(strlen($email))->toBe(Identifier::MAX_EMAIL_LENGTH);

    foreach (range(1, 3) as $_) {
        $limiter->hit($id, '2001:0db8:85a3:0000:0000:8a2e:0370:7334');
    }

    expect(fn () => $limiter->hit($id, '2001:0db8:85a3:0000:0000:8a2e:0370:7334'))->toThrow(TooManyCodeRequests::class)
        ->and(DB::table('cache')->where('key', 'like', '%'.hash('sha256', $email).'%')->count())->toBeGreaterThan(0);
});

it('throttles a 254 character email full of apostrophes on the database cache store without erroring', function () {
    config(['cache.prefix' => str_repeat('p', 50)]);
    $limiter = new OtpLimiter(new Illuminate\Cache\RateLimiter(Cache::store('database')));
    $email = str_repeat("'", 64).'@'.str_repeat('b', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 61);
    $id = otpId($email);

    expect(strlen($email))->toBe(254);

    foreach (range(1, 3) as $_) {
        $limiter->hit($id, '10.0.0.1');
    }

    expect(fn () => $limiter->hit($id, '10.0.0.1'))->toThrow(TooManyCodeRequests::class);
});

it('fits the verify counters for the longest identifier and address in the database cache store', function () {
    config(['cache.prefix' => str_repeat('p', 50)]);
    $limiter = new OtpLimiter(new Illuminate\Cache\RateLimiter(Cache::store('database')));
    $id = otpId(str_repeat("'", 64).'@'.str_repeat('b', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', 61));
    $ip = '2001:0db8:85a3:0000:0000:8a2e:0370:7334';

    foreach (range(1, 10) as $_) {
        $limiter->hitVerify($id, $ip);
    }

    expect(fn () => $limiter->hitVerify($id, $ip))->toThrow(TooManyCodeRequests::class);
});
