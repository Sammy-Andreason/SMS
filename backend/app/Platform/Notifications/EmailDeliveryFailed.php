<?php

declare(strict_types=1);

namespace App\Platform\Notifications;

use RuntimeException;
use Throwable;

/**
 * What is reported when the mailer refuses an email delivery: the delivery and the class of the mailer's error only.
 * The mailer's own exception is not kept (no `previous`): its message and trace may hold the address and the text.
 */
final class EmailDeliveryFailed extends RuntimeException
{
    public static function for(string $deliveryId, Throwable $mailerError): self
    {
        return new self("Email delivery [{$deliveryId}] failed: the mailer raised ".$mailerError::class.'.');
    }
}
