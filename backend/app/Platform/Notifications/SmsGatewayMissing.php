<?php

declare(strict_types=1);

namespace App\Platform\Notifications;

use RuntimeException;

/**
 * No SMS gateway is set up (phase C review I5: in production the log driver is refused, and no gateway driver is
 * built yet): the Notifier refuses an SMS before it writes or meters anything. A sender asks Notifier::smsReady()
 * first and says so instead of sending.
 */
final class SmsGatewayMissing extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('No SMS gateway is set up.');
    }
}
