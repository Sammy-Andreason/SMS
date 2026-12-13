<?php

declare(strict_types=1);

namespace App\Platform\Notifications;

/**
 * The channels a notification type may name in its module manifest (`notifications.<type>.channels`). `inbox` is the
 * in-app inbox (platform.inbox.view); `push` is a hint to the inbox, so a type that pushes also names `inbox`
 * (ModuleManifest refuses it otherwise).
 */
enum Channel: string
{
    case Sms = 'sms';
    case Email = 'email';
    case Inbox = 'inbox';
    case Push = 'push';
}
