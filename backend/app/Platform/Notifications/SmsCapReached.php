<?php

declare(strict_types=1);

namespace App\Platform\Notifications;

use App\Platform\Notifications\Models\NotificationDelivery;
use RuntimeException;

/**
 * The school's monthly SMS cap would be passed (D31): nothing was sent, the `skipped_cap` delivery is on record, and
 * the caller should stop sending for the month.
 */
final class SmsCapReached extends RuntimeException
{
    public function __construct(public readonly NotificationDelivery $delivery)
    {
        parent::__construct('The school\'s monthly SMS cap is reached.');
    }
}
