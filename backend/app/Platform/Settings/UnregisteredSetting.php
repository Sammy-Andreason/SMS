<?php

declare(strict_types=1);

namespace App\Platform\Settings;

use LogicException;

/** A setting key no manifest (nor PlatformSettings) registers: a programming error, never a user's. */
final class UnregisteredSetting extends LogicException
{
    public static function key(string $key): self
    {
        return new self("The setting [{$key}] is not registered.");
    }
}
