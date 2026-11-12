<?php

declare(strict_types=1);

namespace App\Platform\Authorization;

/**
 * The role => permission keys map built from the module manifests. A stub until Task 8
 * fills it; the route authorisation guard rail already depends on its shape.
 */
final class PermissionRegistry
{
    /**
     * @return array<string, list<string>> role value => permission keys
     */
    public static function map(): array
    {
        return [];
    }
}
