<?php

declare(strict_types=1);

use App\Platform\Identity\IdentifierType;
use App\Platform\Identity\Jobs\SendLoginCode;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Sms\LogSmsSender;
use App\Platform\Identity\Sms\SmsSender;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;

it('binds the log driver outside production', function () {
    config(['sms.enabled' => true, 'sms.driver' => 'log']);

    expect(app(SmsSender::class))->toBeInstanceOf(LogSmsSender::class);
});

it('refuses the log driver in production', function () {
    config(['sms.enabled' => true, 'sms.driver' => 'log']);
    app()->detectEnvironment(fn (): string => 'production');

    expect(fn () => app(SmsSender::class))->toThrow(RuntimeException::class);
});

// The same danger as the log SMS driver: a mailer that only writes to a file or to memory would put live login
// codes in storage/logs and deliver nothing (final review M7). .env.example ships MAIL_MAILER=log.
it('refuses to send a login code through a mailer that delivers nothing in production', function (string $mailer) {
    config(['mail.default' => $mailer]);
    $sms = fakeSmsInstall();
    app()->detectEnvironment(fn (): string => 'production');

    expect(fn () => (new SendLoginCode(IdentifierType::Email, 'pema@example.com', '123456'))->handle($sms))
        ->toThrow(RuntimeException::class, "The [{$mailer}] mailer cannot be used in production");
    // A text is not mail: the phone path is unaffected by the mailer.
    (new SendLoginCode(IdentifierType::Phone, '+97517123456', '123456'))->handle($sms);
    expect($sms->sent)->toHaveCount(1);
})->with(['log', 'array']);

it('sends a login code through the log mailer outside production', function () {
    config(['mail.default' => 'array']);

    (new SendLoginCode(IdentifierType::Email, 'pema@example.com', '123456'))->handle(fakeSmsInstall());

    $transport = Mail::mailer('array')->getSymfonyTransport();

    expect($transport)->toBeInstanceOf(ArrayTransport::class)
        ->and($transport instanceof ArrayTransport ? $transport->messages()->count() : 0)->toBe(1);
});

it('lets the code generator be replaced only while running tests', function () {
    app()->detectEnvironment(fn (): string => 'production');

    expect(fn () => app(LoginCodeService::class)->generateCodeUsing(fn (): string => '000000'))->toThrow(LogicException::class);
});
