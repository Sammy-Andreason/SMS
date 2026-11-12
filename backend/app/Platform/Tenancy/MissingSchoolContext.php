<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use RuntimeException;

/**
 * Tenant data was touched while no school was set. Fails closed, loudly.
 */
final class MissingSchoolContext extends RuntimeException
{
    public static function make(string $while): self
    {
        return new self("No school is set while {$while}.");
    }
}
