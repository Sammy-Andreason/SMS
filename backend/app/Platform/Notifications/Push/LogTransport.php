<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Push;

use Illuminate\Support\Facades\Log;

/** Development driver (PUSH_DRIVER=log): writes the type, school and record ids to the log instead of pushing. */
final class LogTransport implements PushTransport
{
    public function send(PushMessage $message, string $token): PushResult
    {
        Log::info('push', $message->data());

        return PushResult::Sent;
    }
}
