<?php

declare(strict_types=1);

namespace App\Platform\Notifications;

/** The operating system of a device that registered a push token (device_tokens.platform). */
enum DevicePlatform: string
{
    case Android = 'android';
    case Ios = 'ios';
}
