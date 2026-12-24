<?php

declare(strict_types=1);

namespace App\Platform\Identity\Sms;

use LogicException;

/** The sender while SMS is off (SmsSwitch): it may be asked for, by a job that sends an email, but never sends. */
final class NoSmsSender implements SmsSender
{
    public function send(string $e164, string $message): void
    {
        throw new LogicException('SMS is off (sms.enabled): nothing may be sent by SMS.');
    }
}
