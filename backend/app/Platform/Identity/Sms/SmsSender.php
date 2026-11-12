<?php

declare(strict_types=1);

namespace App\Platform\Identity\Sms;

interface SmsSender
{
    /** @param string $e164 The recipient as `+975XXXXXXXX`. */
    public function send(string $e164, string $message): void;
}
