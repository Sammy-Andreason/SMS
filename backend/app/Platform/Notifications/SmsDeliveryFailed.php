<?php

declare(strict_types=1);

namespace App\Platform\Notifications;

use RuntimeException;
use Throwable;

/**
 * What is reported when the gateway refuses a delivery: the delivery and the class of the gateway's error only. The
 * gateway's own exception is not kept (no `previous`): its message and trace may hold the number and the text.
 */
final class SmsDeliveryFailed extends RuntimeException
{
    public static function for(string $deliveryId, Throwable $gatewayError): self
    {
        return new self("SMS delivery [{$deliveryId}] failed: the gateway raised ".$gatewayError::class.'.');
    }
}
