<?php

declare(strict_types=1);

namespace App\Platform\Notifications;

use App\Platform\Notifications\Models\NotificationDelivery;
use RuntimeException;

/**
 * The school's monthly SMS cap would be passed (D31): nothing was sent and the caller should stop sending for the
 * month. The `skipped_cap` delivery is written in the Notifier's transaction, outside it once that closes: it is kept
 * only if the caller's own transaction commits. A caller catches this inside its transaction and lets that commit;
 * it never lets this escape a DB::transaction closure, which would roll the skipped delivery back.
 */
final class SmsCapReached extends RuntimeException
{
    public function __construct(public readonly NotificationDelivery $delivery)
    {
        parent::__construct('The school\'s monthly SMS cap is reached.');
    }
}
