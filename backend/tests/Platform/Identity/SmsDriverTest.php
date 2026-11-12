<?php

declare(strict_types=1);

use App\Platform\Identity\Sms\LogSmsSender;
use App\Platform\Identity\Sms\SmsSender;

it('binds the log driver outside production', function () {
    config(['sms.driver' => 'log']);

    expect(app(SmsSender::class))->toBeInstanceOf(LogSmsSender::class);
});

it('refuses the log driver in production', function () {
    config(['sms.driver' => 'log']);
    app()->detectEnvironment(fn (): string => 'production');

    expect(fn () => app(SmsSender::class))->toThrow(RuntimeException::class);
});
