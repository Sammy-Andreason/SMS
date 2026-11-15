<?php

declare(strict_types=1);

namespace App\Platform\Notifications;

/** The channels a notification type may name in its module manifest (`notifications.<type>.channels`). */
enum Channel: string
{
    case Sms = 'sms';
    case Email = 'email';
}
