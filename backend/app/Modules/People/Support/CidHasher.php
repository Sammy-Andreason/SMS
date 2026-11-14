<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use RuntimeException;
use SensitiveParameter;

/**
 * The blind index of a CID number (ARCHITECTURE 3.10): an HMAC-SHA256 under its own key
 * (config identity.cid_hmac_key, not APP_KEY), so duplicates are found by equality without storing the number in
 * clear. It fails closed: with no key it refuses to hash rather than store a guessable index. Nothing it throws
 * carries the CID.
 */
final class CidHasher
{
    /** The longest CID (or passport number) stored, counted after spaces are removed. */
    public const int MAX = 32;

    /**
     * A CID field's value as stored: free text, every whitespace character removed, at most MAX characters; null
     * when blank. Anything else throws $invalid, which is built by the caller and never carries the value.
     */
    public static function parse(#[SensitiveParameter] mixed $value, FieldError $invalid): ?string
    {
        $cid = FieldInput::text($value, $invalid);
        $cid = $cid === null ? '' : self::normalize($cid);

        if (mb_strlen($cid) > self::MAX) {
            throw $invalid;
        }

        return $cid === '' ? null : $cid;
    }

    /** The CID as stored and hashed: every whitespace character removed. */
    public static function normalize(#[SensitiveParameter] string $cid): string
    {
        return (string) preg_replace('/\s+/u', '', $cid);
    }

    public static function hash(#[SensitiveParameter] string $cid): string
    {
        return hash_hmac('sha256', self::normalize($cid), self::key());
    }

    /** Throws unless the key is set and usable (PeopleServiceProvider calls this at boot in production). */
    public static function assertConfigured(): void
    {
        self::key();
    }

    private static function key(): string
    {
        $key = config('identity.cid_hmac_key');

        if (! is_string($key) || $key === '') {
            throw new RuntimeException('The CID blind-index key (identity.cid_hmac_key, CID_HMAC_KEY) is not set.');
        }

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            return is_string($decoded) && $decoded !== ''
                ? $decoded
                : throw new RuntimeException('The CID blind-index key (identity.cid_hmac_key) is not valid base64.');
        }

        return $key;
    }
}
