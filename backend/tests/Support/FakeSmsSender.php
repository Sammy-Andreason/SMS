<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Platform\Identity\Sms\SmsSender;

/** Records every text instead of sending it. */
final class FakeSmsSender implements SmsSender
{
    /** @var list<array{to: string, message: string}> */
    public array $sent = [];

    public function send(string $e164, string $message): void
    {
        $this->sent[] = ['to' => $e164, 'message' => $message];
    }
}
