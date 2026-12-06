<?php

declare(strict_types=1);

namespace App\Modules\Banking\Calculation;

use App\Modules\Banking\Parsers\ParsedLine;
use App\Platform\Support\ReferenceKey;
use Illuminate\Support\Str;

/**
 * What makes a statement line the same line when it comes again (design 3.10; Review Focus 2): the SHA-256 of its
 * date, money in, money out, reference (its key, ReferenceKey, or the reference's text when it has no key), the
 * description's text (trimmed, spaces collapsed, lower case: so another export of the same line, spaced or cased
 * otherwise, is still known; review I2), and its ordinal among the identical lines of that day in the file (0 for the
 * first, 1 for its twin).
 * So two genuine identical lines on one day both survive (ordinals 0 and 1), and the same lines in an overlapping or
 * repeated statement hash the same and are not added twice (`unique (school_id, bank_account_id, line_hash)`). The
 * parts are JSON-encoded, so no two different lines can join into the same text.
 */
final class LineHash
{
    public static function of(ParsedLine $line, int $ordinal): string
    {
        return hash('sha256', self::identity($line).'|'.$ordinal);
    }

    /**
     * Every line's hash, in order: each line's ordinal counted among the identical lines before it in $lines.
     *
     * @param  list<ParsedLine>  $lines
     * @return list<string>
     */
    public static function all(array $lines): array
    {
        $seen = [];
        $hashes = [];
        foreach ($lines as $line) {
            $identity = self::identity($line);
            $ordinal = $seen[$identity] ?? 0;
            $seen[$identity] = $ordinal + 1;
            $hashes[] = self::of($line, $ordinal);
        }

        return $hashes;
    }

    /** The line without its ordinal, as one unambiguous text. */
    private static function identity(ParsedLine $line): string
    {
        return json_encode([
            $line->date->toDateString(),
            $line->in->chhetrum,
            $line->out->chhetrum,
            ReferenceKey::of($line->reference) ?? ($line->reference === null ? null : self::text($line->reference)),
            self::text($line->description),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** Text as a line is known by: trimmed, each run of spaces one space, lower case (review I2). */
    private static function text(string $text): string
    {
        return mb_strtolower(trim(Str::of($text)->replaceMatches('/[\s\p{Z}]+/u', ' ')->toString()));
    }
}
