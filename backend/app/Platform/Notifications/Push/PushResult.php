<?php

declare(strict_types=1);

namespace App\Platform\Notifications\Push;

/**
 * How one push went. `TokenGone` (FCM's UNREGISTERED) deletes the device token; `Failed` is every other refusal,
 * INVALID_ARGUMENT included, since it can mean a bad payload rather than a dead token (S10). The value is what a
 * delivery that did not send records as its error.
 */
enum PushResult: string
{
    case Sent = 'sent';
    case TokenGone = 'token_gone';
    case Failed = 'failed';
}
