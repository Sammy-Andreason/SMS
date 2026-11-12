<?php

declare(strict_types=1);

namespace App\Platform\Identity\Sms;

use Illuminate\Support\Facades\Log;

/** Development driver: writes the text to the `sms` log channel instead of sending it. */
final class LogSmsSender implements SmsSender
{
    public function send(string $e164, string $message): void
    {
        Log::channel('sms')->info($message, ['to' => $e164]);
    }
}
