<?php

declare(strict_types=1);

namespace App\Platform\Database;

/**
 * Text a person typed, for a LIKE / ILIKE search: the one escape (Postgres's default escape is the backslash) and the
 * one way a search is split into words. The kit's table search and the module searches share it.
 */
final class Like
{
    /** The longest search read; the rest is ignored. */
    public const int MAX_TERM = 100;

    /** $text taken literally inside a pattern: a typed % or _ (or the escape itself) is no wildcard. */
    public static function literal(string $text): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $text);
    }

    /** The search as typed, trimmed and capped at MAX_TERM characters. */
    public static function term(string $typed): string
    {
        return mb_substr(trim($typed), 0, self::MAX_TERM);
    }

    /**
     * The words of a search (term()), split on whitespace.
     *
     * @return list<string>
     */
    public static function words(string $typed): array
    {
        return preg_split('/\s+/u', self::term($typed), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** `%word%`, for a match anywhere. */
    public static function containing(string $text): string
    {
        return '%'.self::literal($text).'%';
    }
}
