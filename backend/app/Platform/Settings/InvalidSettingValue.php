<?php

declare(strict_types=1);

namespace App\Platform\Settings;

use LogicException;

/** A setting registered with a type, default or rules that do not fit together: a programming error. */
final class InvalidSettingValue extends LogicException
{
    public static function in(string $key, string $problem): self
    {
        return new self("The setting [{$key}] {$problem}.");
    }
}
