<?php

declare(strict_types=1);

namespace App\Platform\Audit;

/**
 * Which casts keep a column encrypted (review m5): a cast named `encrypted` or `encrypted:<type>`, and the framework's
 * encrypted cast classes (`AsEncryptedCollection`, `AsEncryptedArrayObject`, with or without arguments). Auditable
 * redacts every such column, and its guard rail walks every model with the same answer, so a column cast one of the
 * other ways cannot reach the audit log in clear.
 */
final class EncryptedCasts
{
    private const string CAST_CLASS_PREFIX = 'Illuminate\\Database\\Eloquent\\Casts\\AsEncrypted';

    public static function is(string $cast): bool
    {
        return str_starts_with($cast, 'encrypted') || str_starts_with(ltrim($cast, '\\'), self::CAST_CLASS_PREFIX);
    }
}
