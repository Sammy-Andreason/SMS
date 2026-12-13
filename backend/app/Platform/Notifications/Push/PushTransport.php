<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Push;

/**
 * Sends one push to one device token. Chosen by `config('push.driver')`: `fcm` (FcmTransport), `log` (LogTransport,
 * the development default) or `fake` (the test suite's recorder). A transport answers an HTTP refusal with a
 * PushResult; it throws only when the service could not be reached, so SendPushDelivery tries again.
 */
interface PushTransport
{
    public function send(PushMessage $message, string $token): PushResult;
}
